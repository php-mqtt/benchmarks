<?php

declare(strict_types=1);

namespace PhpMqtt\Benchmarks\Scenario;

use PhpMqtt\Benchmarks\Support\Stats;
use PhpMqtt\Benchmarks\Support\System;
use PhpMqtt\Benchmarks\Transport\ScriptedTransport;

/**
 * Repeated-batch memory and file-descriptor leak check.
 *
 * Every batch creates a fresh client + transport pair, connects, subscribes, receives
 * inbound messages, publishes QoS 1 messages, processes acknowledgements and disconnects.
 * After a warmup phase the scenario samples PHP heap usage, process RSS and the number of
 * open file descriptors (from /proc/self/fd) after a full gc_collect_cycles() and computes
 * the linear growth slope per batch.
 */
final class LeakMemoryScenario implements ScenarioInterface
{
    public function name(): string
    {
        return 'leak_memory';
    }

    public function description(): string
    {
        return 'Repeated-batch memory / RSS / file-descriptor leak check with warmup, gc_collect_cycles() and per-batch slopes.';
    }

    public function metricDefinitions(): array
    {
        return [
            'memory_slope_bytes_per_batch' => new MetricDefinition('memory_slope_bytes_per_batch', 'bytes/batch', false, null, 'PHP heap slope'),
            'rss_slope_bytes_per_batch' => new MetricDefinition('rss_slope_bytes_per_batch', 'bytes/batch', false, null, 'RSS slope'),
            'fd_slope_per_batch' => new MetricDefinition('fd_slope_per_batch', 'fds/batch', false, null, 'Open file descriptor slope'),
            'memory_bytes_after_warmup' => new MetricDefinition('memory_bytes_after_warmup', 'bytes', false, null, 'PHP heap after warmup'),
            'rss_bytes_after_warmup' => new MetricDefinition('rss_bytes_after_warmup', 'bytes', false, null, 'RSS after warmup'),
            'fd_after_warmup' => new MetricDefinition('fd_after_warmup', 'fds', false, null, 'Open file descriptors after warmup'),
            'peak_memory_bytes' => new MetricDefinition('peak_memory_bytes', 'bytes', false, null, 'Peak PHP memory'),
        ];
    }

    public function defaultParameters(): array
    {
        return [
            'warmup_batches' => 2,
            'batches' => 8,
            'messages_per_batch' => 500,
            'inbound_per_batch' => 100,
            'payload_bytes' => 64,
            'memory_slope_threshold_bytes' => 65536,
            'rss_slope_threshold_bytes' => 524288,
            'topic_prefix' => 'benchmarks/leak',
        ];
    }

    public function run(ScenarioContext $context): ScenarioResult
    {
        $adapter        = $context->adapter;
        $warmupBatches  = max(1, $context->intParameter('warmup_batches', 2));
        $batches        = max(2, $context->intParameter('batches', 8));
        $messages       = max(1, $context->intParameter('messages_per_batch', 500));
        $inbound        = max(0, $context->intParameter('inbound_per_batch', 100));
        $payloadBytes   = max(1, $context->intParameter('payload_bytes', 64));
        $memoryLimit    = (float) $context->parameter('memory_slope_threshold_bytes', 65536);
        $rssLimit       = (float) $context->parameter('rss_slope_threshold_bytes', 524288);
        $topicPrefix    = trim($context->stringParameter('topic_prefix', 'benchmarks/leak'), '/');
        $payload        = str_repeat('l', $payloadBytes);
        $inboundPayload = str_repeat('m', $payloadBytes);

        for ($i = 0; $i < $warmupBatches; $i++) {
            $this->runBatch($adapter, $topicPrefix . '/warmup/' . $i, $payload, $inboundPayload, $messages, $inbound);
            gc_collect_cycles();
        }

        $samples = [];

        for ($batch = 0; $batch < $batches; $batch++) {
            $this->runBatch($adapter, $topicPrefix . '/batch/' . $batch, $payload, $inboundPayload, $messages, $inbound);
            gc_collect_cycles();
            gc_mem_caches();

            $samples[] = [
                'batch' => $batch,
                'memory_bytes' => System::memoryUsage(),
                'memory_real_bytes' => System::memoryRealUsage(),
                'rss_bytes' => System::rssBytes(),
                'fd_count' => System::fdCount(),
            ];
        }

        $indices = array_column($samples, 'batch');
        $memoryValues = array_column($samples, 'memory_bytes');
        $rssValues = array_map(static fn (?int $value): int => $value ?? 0, array_column($samples, 'rss_bytes'));

        $memorySlope = Stats::linearSlope($memoryValues, $indices);
        $rssSlope = Stats::linearSlope($rssValues, $indices);

        $fdValues = array_column($samples, 'fd_count');
        $fdAvailable = $fdValues !== [] && $fdValues[0] !== null && !in_array(null, $fdValues, true);
        $fdSlope = 0.0;
        $fdDelta = 0;
        if ($fdAvailable) {
            $fdTyped = array_map('intval', $fdValues);
            $fdSlope = Stats::linearSlope($fdTyped, $indices);
            $fdDelta = max($fdTyped) - min($fdTyped);
        }

        $metrics = [
            'memory_slope_bytes_per_batch' => $memorySlope,
            'rss_slope_bytes_per_batch' => $rssSlope,
            'fd_slope_per_batch' => $fdSlope,
            'memory_bytes_after_warmup' => (float) $memoryValues[0],
            'rss_bytes_after_warmup' => (float) $rssValues[0],
            'fd_after_warmup' => (float) ($fdAvailable ? (int) $fdValues[0] : 0),
            'peak_memory_bytes' => (float) System::peakMemoryUsage(),
        ];

        $invariants = [
            [
                'name' => 'memory_slope_stable',
                'passed' => $memorySlope <= $memoryLimit,
                'detail' => sprintf('PHP heap slope %.1f bytes/batch (threshold <= %.0f).', $memorySlope, $memoryLimit),
                'actual' => $memorySlope,
                'threshold' => $memoryLimit,
            ],
            [
                'name' => 'rss_slope_stable',
                'passed' => $rssSlope <= $rssLimit,
                'detail' => sprintf('RSS slope %.1f bytes/batch (threshold <= %.0f).', $rssSlope, $rssLimit),
                'actual' => $rssSlope,
                'threshold' => $rssLimit,
            ],
            [
                'name' => 'fd_stable',
                'passed' => !$fdAvailable || $fdDelta <= 1,
                'detail' => $fdAvailable
                    ? sprintf('Open file descriptors delta %d over %d batches (threshold <= 1).', $fdDelta, $batches)
                    : 'File descriptor count unavailable (/proc/self/fd missing); check skipped.',
                'actual' => $fdAvailable ? $fdDelta : null,
                'threshold' => 1,
            ],
        ];

        return new ScenarioResult($metrics, $invariants, [
            'samples' => $samples,
            'thresholds' => [
                'memory_slope_bytes_per_batch' => $memoryLimit,
                'rss_slope_bytes_per_batch' => $rssLimit,
                'fd_delta' => 1,
            ],
            'workload' => [
                'warmup_batches' => $warmupBatches,
                'measured_batches' => $batches,
                'messages_per_batch' => $messages,
                'inbound_per_batch' => $inbound,
            ],
            'gc_mem_caches_called' => true,
        ]);
    }

    private function runBatch(
        \PhpMqtt\Benchmarks\Adapter\TargetAdapter $adapter,
        string $topicPrefix,
        string $payload,
        string $inboundPayload,
        int $messages,
        int $inbound,
    ): void {
        $transport = new ScriptedTransport(true);
        $clientId  = preg_replace('/[^A-Za-z0-9_.\/-]/', '-', $topicPrefix . '-' . getmypid()) ?? 'bench-leak';
        $client    = $adapter->createClient($transport, $clientId);
        $received  = 0;
        $loopStart = microtime(true);

        $adapter->connect($client);
        $adapter->subscribe($client, $topicPrefix . '/inbound/#', static function () use (&$received): void {
            $received++;
        }, 0);
        $adapter->loopOnce($client, $loopStart, false);

        for ($i = 0; $i < $messages; $i++) {
            $adapter->publish($client, $topicPrefix . '/outbound/' . ($i % 16), $payload, 1);
        }
        $adapter->loopOnce($client, $loopStart, false);

        for ($i = 0; $i < $inbound; $i++) {
            $transport->queuePublish($topicPrefix . '/inbound/' . ($i % 16), $inboundPayload, 0);
        }
        $adapter->loopOnce($client, $loopStart, false);

        $adapter->disconnect($client);

        if ($received !== $inbound) {
            throw new \RuntimeException(sprintf('Leak workload received %d of %d inbound messages.', $received, $inbound));
        }

        unset($client, $transport);
    }
}
