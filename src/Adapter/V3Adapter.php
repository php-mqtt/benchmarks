<?php

declare(strict_types=1);

namespace PhpMqtt\Benchmarks\Adapter;

use PhpMqtt\Client\Contracts\Transport;
use PhpMqtt\Client\Mqtt3Client;
use PhpMqtt\Client\Mqtt3ProtocolVersion;
use PhpMqtt\Client\Repositories\MemoryRepository;

/**
 * Adapter for php-mqtt/client v3 refs, where Mqtt3Client is constructed with host and port.
 */
final class V3Adapter implements TargetAdapter
{
    public function __construct(
        private readonly string $host,
        private readonly int $port = 1883,
    ) {
    }

    public function name(): string
    {
        return 'V3Adapter';
    }

    public function createClient(
        ?Transport $transport,
        string $clientId,
        ?object $repository = null,
    ): object {
        return new Mqtt3Client(
            $this->host,
            $this->port,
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
        return null;
    }

    public function createRedisRepository(string $host, int $port, string $sessionId, string $keyPrefix): ?object
    {
        return null;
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
