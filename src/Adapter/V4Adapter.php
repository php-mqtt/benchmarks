<?php

declare(strict_types=1);

namespace PhpMqtt\Benchmarks\Adapter;

use PhpMqtt\Client\Contracts\Transport;
use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\Mqtt3Client;
use PhpMqtt\Client\Mqtt3ProtocolVersion;
use PhpMqtt\Client\Repositories\MemoryRepository;
use PhpMqtt\Client\Repositories\SqliteRepository;

/**
 * Adapter for php-mqtt/client v4 refs, where Mqtt3Client is constructed with an Endpoint.
 */
final class V4Adapter implements TargetAdapter
{
    public function __construct(
        private readonly string $host,
        private readonly int $port = 1883,
    ) {
    }

    public function name(): string
    {
        return 'V4Adapter';
    }

    public function createClient(
        ?Transport $transport,
        string $clientId,
        ?object $repository = null,
    ): object {
        return new Mqtt3Client(
            Endpoint::createTcp($this->host, $this->port),
            $clientId,
            Mqtt3ProtocolVersion::MQTT_3_1_1,
            $repository,
            null,
            $transport,
        );
    }

    public function createMemoryRepository(): ?object
    {
        return new MemoryRepository();
    }

    public function createSqliteRepository(string $databasePath, string $sessionId): ?object
    {
        if (!class_exists(SqliteRepository::class) || !method_exists(SqliteRepository::class, 'createForFile')) {
            return null;
        }

        if (!extension_loaded('pdo_sqlite')) {
            return null;
        }

        return SqliteRepository::createForFile(
            $databasePath,
            $sessionId,
            SqliteRepository::DEFAULT_BUSY_TIMEOUT_MS,
            SqliteRepository::SYNCHRONOUS_NORMAL,
        );
    }

    public function createRedisRepository(string $host, int $port, string $sessionId, string $keyPrefix): ?object
    {
        $class = 'PhpMqtt\\Client\\Repositories\\RedisRepository';
        if (!class_exists($class) || !method_exists($class, 'create') || !extension_loaded('redis')) {
            return null;
        }

        $redis = new \Redis();
        if (!$redis->connect($host, $port, 1.0)) {
            throw new \RuntimeException(sprintf('Could not connect to Redis at %s:%d.', $host, $port));
        }

        return $class::create($redis, $sessionId, $keyPrefix);
    }

    public function connect(object $client, bool $cleanSession = false): void
    {
        $client->connect(null, $cleanSession);
    }

    public function disconnect(object $client): void
    {
        $client->disconnect();
    }

    public function publish(object $client, string $topic, string $message, int $qualityOfService): void
    {
        $client->publish($topic, $message, $qualityOfService);
    }

    public function subscribe(object $client, string $topicFilter, callable $callback, int $qualityOfService): void
    {
        $client->subscribe($topicFilter, $callback, $qualityOfService);
    }

    public function loopOnce(object $client, float $loopStartedAt, bool $allowSleep = false): void
    {
        $client->loopOnce($loopStartedAt, $allowSleep);
    }

    public function loop(object $client, bool $allowSleep = false, bool $exitWhenQueuesEmpty = false, ?int $queueWaitLimit = null): void
    {
        $client->loop($allowSleep, $exitWhenQueuesEmpty, $queueWaitLimit);
    }

    public function interrupt(object $client): void
    {
        $client->interrupt();
    }

    public function isConnected(object $client): bool
    {
        return $client->isConnected();
    }

    public function getHost(object $client): string
    {
        return $client->getHost();
    }

    public function getPort(object $client): int
    {
        return $client->getPort();
    }

    public function getReceivedBytes(object $client): int
    {
        return $client->getReceivedBytes();
    }

    public function getSentBytes(object $client): int
    {
        return $client->getSentBytes();
    }
}
