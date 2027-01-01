<?php

declare(strict_types=1);

namespace PhpMqtt\Benchmarks\Scenario;

use PhpMqtt\Benchmarks\Support\Stats;
use PhpMqtt\Benchmarks\Transport\ScriptedTransport;

/**
 * Pending outgoing queue scaling benchmark.
 *
 * Publishes QoS 1 messages while PUBACKs are withheld, growing the pending queue to 1k / 4k / 16k
 * entries, then drains the acknowledgements. Comparing the per-size times (and the log-log slope)
 * exposes quadratic behaviour in repository queue handling or acknowledgement processing.
 */
final class PendingQueueScenario implements ScenarioInterface
{
    public function name(): string
    {
        return 'pending_queue_scaling';
    }

    public function description(): string
    {
        return 'Pending outgoing queue scaling (default 1k / 4k / 16k QoS 1 publishes with withheld PUBACKs) to catch quadratic behaviour.';
    }

    public function metricDefinitions(): array
    {
        $definitions = [];
        foreach ([1000, 4000, 16000] as $size) {
            $definitions['enqueue_ms_' . $size] = new MetricDefinition(
                'enqueue_ms_' . $size,
                'ms',
                false,
                0.30,
                'Enqueue ' . $size . ' pending QoS 1'
            );
            $definitions['drain_ms_' . $size] = new MetricDefinition(
                'drain_ms_' . $size,
                'ms',
                false,
                0.30,
                'Drain ' . $size . ' PUBACKs'
            );
        }

        $definitions['enqueue_scaling_exponent'] = new MetricDefinition(
            'enqueue_scaling_exponent',
            'exponent',
            false,
            null,
            'Enqueue log-log scaling exponent (1 = linear, 2 = quadratic)'
        );
        $definitions['drain_scaling_exponent'] = new MetricDefinition(
            'drain_scaling_exponent',
            'exponent',
            false,
            null,
            'Drain log-log scaling exponent (1 = linear, 2 = quadratic)'
        );

        return $definitions;
    }

    public function defaultParameters(): array
    {
        return [
            'sizes' => [1000, 4000, 16000],
            'payload_bytes' => 64,
            'scaling_exponent_threshold' => 1.5,
            'topic_prefix' => 'benchmarks/pending',
        ];
    }

    public function run(ScenarioContext $context): ScenarioResult
    {
        $adapter     = $context->adapter;
        $sizes       = $context->parameter('sizes', [1000, 4000, 16000]);
        $sizes       = array_values(array_unique(array_map('intval', is_array($sizes) ? $sizes : [1000, 4000, 16000])));
        sort($sizes);
        $sizes       = array_values(array_filter($sizes, static fn (int $size): bool => $size > 0 && $size <= 60000));
        if ($sizes === []) {
            throw new \InvalidArgumentException('pending_queue_scaling requires at least one size between 1 and 60000.');
        }

        $payloadBytes    = max(1, $context->intParameter('payload_bytes', 64));
        $exponentLimit   = (float) $context->parameter('scaling_exponent_threshold', 1.5);
        $topicPrefix     = trim($context->stringParameter('topic_prefix', 'benchmarks/pending'), '/');
        $payload         = str_repeat('p', $payloadBytes);
        $loopStartedAt   = microtime(true);
        $timings         = [];

        // Warm up hot code paths with a small auto-acknowledged run.
        $warmupTransport = new ScriptedTransport(true);
        $warmupClient    = $adapter->createClient($warmupTransport, $topicPrefix . '-warmup-' . getmypid());
        $adapter->connect($warmupClient);
        for ($i = 0; $i < 100; $i++) {
            $adapter->publish($warmupClient, $topicPrefix . '/warmup', $payload, 1);
        }
        $adapter->loopOnce($warmupClient, $loopStartedAt, false);
        $adapter->disconnect($warmupClient);
        unset($warmupClient, $warmupTransport);

        foreach ($sizes as $size) {
            $transport = new ScriptedTransport(false);
            $client    = $adapter->createClient($transport, $topicPrefix . '-' . $size . '-' . getmypid());
            $adapter->connect($client);

            $start = hrtime(true);
            for ($i = 0; $i < $size; $i++) {
                $adapter->publish($client, $topicPrefix . '/topic/' . ($i % 16), $payload, 1);
            }
            $enqueueSeconds = (hrtime(true) - $start) / 1e9;

            $transport->flushWithheldPublishAcknowledgements();

            $start      = hrtime(true);
            $iterations = 0;
            do {
                $adapter->loopOnce($client, $loopStartedAt, false);
                $iterations++;
            } while ($transport->getCounters()['pending_incoming_bytes'] > 0 && $iterations < 1000);
            $drainSeconds = (hrtime(true) - $start) / 1e9;

            $adapter->disconnect($client);

            $timings[$size] = [
                'enqueue_ms' => $enqueueSeconds * 1000.0,
                'drain_ms' => $drainSeconds * 1000.0,
                'drain_loop_iterations' => $iterations,
            ];

            unset($client, $transport);
        }

        $metrics = [];
        foreach ($timings as $size => $timing) {
            $metrics['enqueue_ms_' . $size] = $timing['enqueue_ms'];
            $metrics['drain_ms_' . $size]   = $timing['drain_ms'];
        }

        $logSizes      = array_map(static fn (int $size): float => log((float) $size), array_keys($timings));
        $logEnqueue    = array_map(static fn (array $timing): float => log(max($timing['enqueue_ms'], 1e-6)), array_values($timings));
        $logDrain      = array_map(static fn (array $timing): float => log(max($timing['drain_ms'], 1e-6)), array_values($timings));
        $enqueueExp    = count($timings) >= 2 ? Stats::linearSlope($logEnqueue, $logSizes) : 0.0;
        $drainExp      = count($timings) >= 2 ? Stats::linearSlope($logDrain, $logSizes) : 0.0;

        $metrics['enqueue_scaling_exponent'] = $enqueueExp;
        $metrics['drain_scaling_exponent']   = $drainExp;

        $firstSize = array_key_first($timings);
        $lastSize  = array_key_last($timings);
        $enqueueFactor = null;
        $drainFactor   = null;
        if ($firstSize !== null && $lastSize !== null && $firstSize !== $lastSize && $timings[$firstSize]['enqueue_ms'] > 0 && $timings[$firstSize]['drain_ms'] > 0) {
            $enqueueFactor = ($timings[$lastSize]['enqueue_ms'] / $timings[$firstSize]['enqueue_ms']) / ($lastSize / $firstSize);
            $drainFactor   = ($timings[$lastSize]['drain_ms'] / $timings[$firstSize]['drain_ms']) / ($lastSize / $firstSize);
        }

        $invariants = [
            [
                'name' => 'pending_enqueue_scaling_near_linear',
                'passed' => $enqueueExp <= $exponentLimit,
                'detail' => sprintf('Enqueue log-log exponent %.3f (threshold <= %.2f).', $enqueueExp, $exponentLimit),
                'actual' => $enqueueExp,
                'threshold' => $exponentLimit,
            ],
            [
                'name' => 'pending_drain_scaling_near_linear',
                'passed' => $drainExp <= $exponentLimit,
                'detail' => sprintf('Drain log-log exponent %.3f (threshold <= %.2f).', $drainExp, $exponentLimit),
                'actual' => $drainExp,
                'threshold' => $exponentLimit,
            ],
        ];

        $details = [
            'timings' => $timings,
            'normalized_growth_factor' => [
                'enqueue' => $enqueueFactor,
                'drain' => $drainFactor,
            ],
            'interpretation' => 'A linear implementation yields exponent ~1.0 and a normalized growth factor ~1.0 (2.0 would be quadratic).',
        ];

        return new ScenarioResult($metrics, $invariants, $details);
    }
}
