<?php

declare(strict_types=1);

namespace PhpMqtt\Benchmarks\Scenario;

use PhpMqtt\Benchmarks\Support\Stats;
use PhpMqtt\Benchmarks\Support\System;

/**
 * Broker-backed continuous throughput soak.
 *
 * Two clients (publisher and subscriber) talk to a real, pinned Mosquitto broker over TCP.
 * The publisher continuously sends QoS 1 messages for the configured duration while the
 * subscriber receives them. Invariants verify complete delivery, stable PHP memory/RSS,
 * stable file descriptors and a live connection at the end of the measured window.
 */
final class BrokerSoakScenario implements ScenarioInterface
{
    public function name(): string
    {
        return 'broker_soak';
    }

    public function description(): string
    {
        return 'Continuous QoS 1 publish/subscribe throughput soak against a real pinned Mosquitto broker with memory/RSS/FD stability invariants.';
    }

    public function metricDefinitions(): array
    {
        return [
            'messages_per_sec' => new MetricDefinition('messages_per_sec', 'msg/s', true, 0.25, 'Soak throughput'),
            'published_messages' => new MetricDefinition('published_messages', 'messages', true, null, 'Published messages'),
            'received_messages' => new MetricDefinition('received_messages', 'messages', true, null, 'Received messages'),
            'soak_memory_slope_bytes_per_sec' => new MetricDefinition('soak_memory_slope_bytes_per_sec', 'bytes/s', false, null, 'PHP heap slope during soak'),
            'soak_rss_slope_bytes_per_sec' => new MetricDefinition('soak_rss_slope_bytes_per_sec', 'bytes/s', false, null, 'RSS slope during soak'),
            'soak_fd_max_delta' => new MetricDefinition('soak_fd_max_delta', 'fds', false, null, 'Max open FD delta during soak'),
            'drain_seconds' => new MetricDefinition('drain_seconds', 's', false, null, 'Post-window drain duration'),
        ];
    }

    public function defaultParameters(): array
    {
        return [
            'duration_seconds' => 30,
            'warmup_seconds' => 1,
            'drain_timeout_seconds' => 10,
            'payload_bytes' => 64,
            'memory_slope_threshold_bytes_per_sec' => 262144,
            'rss_slope_threshold_bytes_per_sec' => 1048576,
            'fd_max_delta_threshold' => 4,
            'max_in_flight' => 200,
            'topic_prefix' => 'benchmarks/soak',
        ];
    }

    public function run(ScenarioContext $context): ScenarioResult
    {
        $adapter       = $context->adapter;
        $duration      = max(1, $context->intParameter('duration_seconds', 30));
        $warmup        = max(0, min($duration, $context->intParameter('warmup_seconds', 1)));
        $drainTimeout  = max(1, $context->intParameter('drain_timeout_seconds', 10));
        $payloadBytes  = max(1, $context->intParameter('payload_bytes', 64));
        $memoryLimit   = (float) $context->parameter('memory_slope_threshold_bytes_per_sec', 262144);
        $rssLimit      = (float) $context->parameter('rss_slope_threshold_bytes_per_sec', 1048576);
        $fdLimit       = (int) $context->parameter('fd_max_delta_threshold', 4);
        $maxInFlight   = max(1, $context->intParameter('max_in_flight', 200));
        $topicPrefix   = trim($context->stringParameter('topic_prefix', 'benchmarks/soak'), '/');
        $payload       = str_repeat('s', $payloadBytes);
        $suffix        = $context->runId . '-' . $context->targetLabel . '-' . getmypid();

        $publisherId  = preg_replace('/[^A-Za-z0-9_.-]/', '-', 'bench-pub-' . $suffix) ?? 'bench-pub';
        $subscriberId = preg_replace('/[^A-Za-z0-9_.-]/', '-', 'bench-sub-' . $suffix) ?? 'bench-sub';

        $received = 0;
        $subscriber = $adapter->createClient(null, $subscriberId);
        $adapter->connect($subscriber);
        $adapter->subscribe($subscriber, $topicPrefix . '/soak/#', static function () use (&$received): void {
            $received++;
        }, 1);

        $loopStart = microtime(true);
        // Give the broker a moment to acknowledge the SUBSCRIBE before publishing starts.
        for ($i = 0; $i < 100; $i++) {
            $adapter->loopOnce($subscriber, $loopStart, false);
            usleep(1_000);
        }

        $publisher = $adapter->createClient(null, $publisherId);
        $adapter->connect($publisher);
        $publishTopic = $topicPrefix . '/soak/out';

        // Warm up the connection, broker routes and client code paths.
        $warmupEnd = hrtime(true) + (int) ($warmup * 1e9);
        $published = 0;
        while (hrtime(true) < $warmupEnd) {
            if ($published - $received < $maxInFlight) {
                $adapter->publish($publisher, $publishTopic, $payload, 1);
                $published++;
                if ($published % 20 === 0) {
                    $adapter->loopOnce($publisher, $loopStart, false);
                    $adapter->loopOnce($subscriber, $loopStart, false);
                }
            } else {
                $adapter->loopOnce($publisher, $loopStart, false);
                $adapter->loopOnce($subscriber, $loopStart, false);
                if ($published - $received >= $maxInFlight) {
                    usleep(50);
                }
            }
        }
        // Drain warmup messages and acknowledgements before the measured window.
        $warmupDrainEnd = hrtime(true) + 2_000_000_000;
        while ($received < $published && hrtime(true) < $warmupDrainEnd) {
            $adapter->loopOnce($publisher, $loopStart, false);
            $adapter->loopOnce($subscriber, $loopStart, false);
            usleep(1_000);
        }
        $received  = 0;
        $published = 0;

        $samples = [];
        $startNs = hrtime(true);
        $nextSampleNs = $startNs + 1_000_000_000;
        $recordSample = static function () use (&$samples, $startNs): void {
            $samples[] = [
                'elapsed_seconds' => (hrtime(true) - $startNs) / 1e9,
                'memory_bytes' => System::memoryUsage(),
                'rss_bytes' => System::rssBytes(),
                'fd_count' => System::fdCount(),
            ];
        };

        $recordSample();
        $endNs = $startNs + (int) ($duration * 1e9);

        while (hrtime(true) < $endNs) {
            if ($published - $received < $maxInFlight) {
                $adapter->publish($publisher, $publishTopic, $payload, 1);
                $published++;

                if ($published % 20 === 0) {
                    $adapter->loopOnce($publisher, $loopStart, false);
                    $adapter->loopOnce($subscriber, $loopStart, false);
                }
            } else {
                // Flow control: keep the broker/subscriber pipeline bounded so the soak
                // measures steady-state throughput instead of overflowing broker queues.
                $adapter->loopOnce($publisher, $loopStart, false);
                $adapter->loopOnce($subscriber, $loopStart, false);
                if ($published - $received >= $maxInFlight) {
                    usleep(50);
                }
            }

            $now = hrtime(true);
            if ($now >= $nextSampleNs) {
                $recordSample();
                $nextSampleNs += 1_000_000_000;
            }
        }

        $publishElapsed = (hrtime(true) - $startNs) / 1e9;
        $recordSample();

        $connectedAtEnd = $adapter->isConnected($publisher) && $adapter->isConnected($subscriber);

        // Drain all in-flight QoS 1 publish acknowledgements and subscriber deliveries.
        $drainStart = hrtime(true);
        $drainEnd   = $drainStart + (int) ($drainTimeout * 1e9);
        while ($received < $published && hrtime(true) < $drainEnd) {
            $adapter->loopOnce($publisher, $loopStart, false);
            $adapter->loopOnce($subscriber, $loopStart, false);
            usleep(1_000);
        }
        $drainElapsed = (hrtime(true) - $drainStart) / 1e9;

        $adapter->disconnect($publisher);
        $adapter->disconnect($subscriber);

        $times = array_column($samples, 'elapsed_seconds');
        $memoryValues = array_column($samples, 'memory_bytes');
        $rssValues = array_map(static fn (?int $value): int => $value ?? 0, array_column($samples, 'rss_bytes'));
        $memorySlope = Stats::linearSlope($memoryValues, $times);
        $rssSlope = Stats::linearSlope($rssValues, $times);

        $fdValues = array_column($samples, 'fd_count');
        $fdAvailable = $fdValues !== [] && $fdValues[0] !== null && !in_array(null, $fdValues, true);
        $fdDelta = 0;
        if ($fdAvailable) {
            $fdTyped = array_map('intval', $fdValues);
            $fdDelta = max($fdTyped) - min($fdTyped);
        }

        $metrics = [
            'messages_per_sec' => $published / max($publishElapsed, 1e-9),
            'published_messages' => $published,
            'received_messages' => $received,
            'soak_memory_slope_bytes_per_sec' => $memorySlope,
            'soak_rss_slope_bytes_per_sec' => $rssSlope,
            'soak_fd_max_delta' => $fdDelta,
            'drain_seconds' => $drainElapsed,
        ];

        $invariants = [
            [
                'name' => 'soak_all_messages_delivered',
                'passed' => $received === $published,
                'detail' => sprintf('Published %d QoS 1 messages, subscriber received %d.', $published, $received),
                'actual' => $received,
                'threshold' => $published,
            ],
            [
                'name' => 'soak_php_memory_stable',
                'passed' => $memorySlope <= $memoryLimit,
                'detail' => sprintf('PHP heap slope %.1f bytes/s (threshold <= %.0f).', $memorySlope, $memoryLimit),
                'actual' => $memorySlope,
                'threshold' => $memoryLimit,
            ],
            [
                'name' => 'soak_rss_stable',
                'passed' => $rssSlope <= $rssLimit,
                'detail' => sprintf('RSS slope %.1f bytes/s (threshold <= %.0f).', $rssSlope, $rssLimit),
                'actual' => $rssSlope,
                'threshold' => $rssLimit,
            ],
            [
                'name' => 'soak_fd_stable',
                'passed' => !$fdAvailable || $fdDelta <= $fdLimit,
                'detail' => $fdAvailable
                    ? sprintf('Open FD delta %d during soak (threshold <= %d).', $fdDelta, $fdLimit)
                    : 'File descriptor count unavailable (/proc/self/fd missing); check skipped.',
                'actual' => $fdAvailable ? $fdDelta : null,
                'threshold' => $fdLimit,
            ],
            [
                'name' => 'soak_connected_at_window_end',
                'passed' => $connectedAtEnd,
                'detail' => $connectedAtEnd ? 'Publisher and subscriber were connected at the end of the measured window.' : 'A client disconnected during the soak.',
                'actual' => $connectedAtEnd,
            ],
        ];

        return new ScenarioResult($metrics, $invariants, [
            'broker' => ['host' => $context->host, 'port' => $context->port],
            'client_ids' => ['publisher' => $publisherId, 'subscriber' => $subscriberId],
            'publish_topic' => $publishTopic,
            'subscribe_filter' => $topicPrefix . '/soak/#',
            'duration_seconds' => $duration,
            'warmup_seconds' => $warmup,
            'max_in_flight' => $maxInFlight,
            'publish_elapsed_seconds' => $publishElapsed,
            'samples' => $samples,
        ]);
    }
}
