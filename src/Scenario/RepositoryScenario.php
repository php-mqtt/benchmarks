<?php

declare(strict_types=1);

namespace PhpMqtt\Benchmarks\Scenario;

use PhpMqtt\Benchmarks\Transport\ScriptedTransport;

/**
 * Repository-backed QoS 1 publish benchmark.
 *
 * Runs the same public client workload against the in-memory repository and, when the
 * target provides it, the SQLite repository (v4+). A RedisRepository benchmark runs when
 * a Redis server is configured (`redis_host` parameter) and ext-redis is available.
 */
final class RepositoryScenario implements ScenarioInterface
{
    public function name(): string
    {
        return 'repository';
    }

    public function description(): string
    {
        return 'Repository benchmarks: MemoryRepository, SqliteRepository (v4+) and optional RedisRepository via public client publish QoS 1 workload.';
    }

    public function metricDefinitions(): array
    {
        return [
            'memory_publish_qos1_ops_per_sec' => new MetricDefinition('memory_publish_qos1_ops_per_sec', 'ops/s', true, 0.30, 'MemoryRepository QoS 1 publish'),
            'sqlite_publish_qos1_ops_per_sec' => new MetricDefinition('sqlite_publish_qos1_ops_per_sec', 'ops/s', true, 0.30, 'SqliteRepository QoS 1 publish'),
            'redis_publish_qos1_ops_per_sec' => new MetricDefinition('redis_publish_qos1_ops_per_sec', 'ops/s', true, 0.30, 'RedisRepository QoS 1 publish'),
        ];
    }

    public function defaultParameters(): array
    {
        return [
            'ops' => 1000,
            'warmup_ops' => 20,
            'payload_bytes' => 64,
            'redis_host' => null,
            'redis_port' => 6379,
            'topic_prefix' => 'benchmarks/repository',
        ];
    }

    public function run(ScenarioContext $context): ScenarioResult
    {
        $adapter     = $context->adapter;
        $ops         = max(1, $context->intParameter('ops', 1000));
        $warmupOps   = max(0, $context->intParameter('warmup_ops', 20));
        $payloadBytes = max(1, $context->intParameter('payload_bytes', 64));
        $topicPrefix = trim($context->stringParameter('topic_prefix', 'benchmarks/repository'), '/');
        $payload     = str_repeat('r', $payloadBytes);
        $runSuffix   = substr(hash('sha256', $context->runId . '-' . $context->targetLabel . '-' . getmypid() . '-' . random_int(1, PHP_INT_MAX)), 0, 16);

        $metrics    = [];
        $details    = ['backends' => []];
        $invariants = [];

        // --- MemoryRepository ---
        $memoryRepository = $adapter->createMemoryRepository();
        if ($memoryRepository === null) {
            $details['backends']['memory'] = ['status' => 'skipped', 'reason' => 'MemoryRepository not available in target.'];
        } else {
            $result = $this->runWorkload($context, $memoryRepository, $topicPrefix . '/memory/' . $runSuffix, $payload, $ops, $warmupOps);
            $metrics['memory_publish_qos1_ops_per_sec'] = $result['ops_per_sec'];
            $details['backends']['memory'] = ['status' => 'ok'] + $result;
        }

        // --- SqliteRepository (v4+) ---
        $sqlitePath = rtrim($context->workDir, '/') . '/repository-' . $context->targetLabel . '-' . $runSuffix . '.sqlite';
        $sqliteRepository = $adapter->createSqliteRepository($sqlitePath, 'bench-session-' . $runSuffix);
        if ($sqliteRepository === null) {
            $details['backends']['sqlite'] = ['status' => 'skipped', 'reason' => 'SqliteRepository not available in target or pdo_sqlite missing.'];
        } else {
            $result = $this->runWorkload($context, $sqliteRepository, $topicPrefix . '/sqlite/' . $runSuffix, $payload, $ops, $warmupOps);
            $metrics['sqlite_publish_qos1_ops_per_sec'] = $result['ops_per_sec'];
            $details['backends']['sqlite'] = ['status' => 'ok', 'database_path' => $sqlitePath] + $result;
            unset($sqliteRepository);
            foreach ([$sqlitePath, $sqlitePath . '-wal', $sqlitePath . '-shm'] as $file) {
                if (is_file($file)) {
                    @unlink($file);
                }
            }
        }

        // --- RedisRepository (optional, v4+ with ext-redis and a configured server) ---
        $redisHost = $context->parameter('redis_host');
        if ($redisHost === null || $redisHost === '') {
            $redisHost = getenv('BENCH_REDIS_HOST') ?: null;
        }
        if ($redisHost === null || $redisHost === '') {
            $details['backends']['redis'] = ['status' => 'skipped', 'reason' => 'No Redis host configured (redis_host parameter or BENCH_REDIS_HOST).'];
        } else {
            $redisPort = $context->intParameter('redis_port', (int) (getenv('BENCH_REDIS_PORT') ?: 6379));
            try {
                $redisRepository = $adapter->createRedisRepository((string) $redisHost, $redisPort, 'bench-session-' . $runSuffix, 'php-mqtt-bench-' . $runSuffix . '-');
            } catch (\Throwable $exception) {
                $redisRepository = null;
                $details['backends']['redis'] = ['status' => 'skipped', 'reason' => $exception->getMessage()];
            }
            if (isset($redisRepository) && $redisRepository !== null) {
                $result = $this->runWorkload($context, $redisRepository, $topicPrefix . '/redis/' . $runSuffix, $payload, $ops, $warmupOps);
                $metrics['redis_publish_qos1_ops_per_sec'] = $result['ops_per_sec'];
                $details['backends']['redis'] = ['status' => 'ok', 'host' => $redisHost, 'port' => $redisPort] + $result;
            } elseif (!isset($details['backends']['redis'])) {
                $details['backends']['redis'] = ['status' => 'skipped', 'reason' => 'RedisRepository not available in target or ext-redis missing.'];
            }
        }

        $attempted = count(array_filter($details['backends'], static fn (array $backend): bool => $backend['status'] === 'ok'));
        $invariants[] = [
            'name' => 'repository_workloads_completed',
            'passed' => $attempted >= 1,
            'detail' => sprintf('%d repository backend(s) completed the workload.', $attempted),
            'actual' => $attempted,
            'threshold' => 1,
        ];

        return new ScenarioResult($metrics, $invariants, $details);
    }

    /**
     * @return array{ops_per_sec: float, ops: int, elapsed_seconds: float, loop_iterations: int}
     */
    private function runWorkload(
        ScenarioContext $context,
        object $repository,
        string $topic,
        string $payload,
        int $ops,
        int $warmupOps,
    ): array {
        $adapter   = $context->adapter;
        $transport = new ScriptedTransport(true);
        $clientId  = preg_replace('/[^A-Za-z0-9_.\/-]/', '-', $topic . '-' . getmypid()) ?? 'bench-repository';
        $client    = $adapter->createClient($transport, $clientId, $repository);
        $loopStart = microtime(true);

        $adapter->connect($client);

        for ($i = 0; $i < $warmupOps; $i++) {
            $adapter->publish($client, $topic . '/warmup', $payload, 1);
        }
        if ($warmupOps > 0) {
            $adapter->loopOnce($client, $loopStart, false);
        }

        $start = hrtime(true);
        for ($i = 0; $i < $ops; $i++) {
            $adapter->publish($client, $topic . '/' . ($i % 16), $payload, 1);
        }
        $iterations = 0;
        do {
            $adapter->loopOnce($client, $loopStart, false);
            $iterations++;
        } while ($transport->getCounters()['pending_incoming_bytes'] > 0 && $iterations < 1000);
        $elapsed = (hrtime(true) - $start) / 1e9;

        $adapter->disconnect($client);

        return [
            'ops_per_sec' => $ops / max($elapsed, 1e-9),
            'ops' => $ops,
            'elapsed_seconds' => $elapsed,
            'loop_iterations' => $iterations,
        ];
    }
}
