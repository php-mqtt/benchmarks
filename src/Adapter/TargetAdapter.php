<?php

declare(strict_types=1);

namespace PhpMqtt\Benchmarks\Adapter;

use PhpMqtt\Client\Contracts\Transport;

/**
 * Normalizes the public client API differences between php-mqtt/client versions/refs.
 *
 * Every scenario only talks to the client through this interface so the same workload can
 * run against v3 and v4 refs without loading two client versions in one process.
 */
interface TargetAdapter
{
    /**
     * Human-readable adapter name reported in benchmark results.
     */
    public function name(): string;

    /**
     * Creates a protocol version 3.1.1 client bound to the adapter's host/port.
     */
    public function createClient(
        ?Transport $transport,
        string $clientId,
        ?object $repository = null,
    ): object;

    public function createMemoryRepository(): ?object;

    /**
     * Returns null when the target does not provide the SQLite repository.
     */
    public function createSqliteRepository(string $databasePath, string $sessionId): ?object;

    /**
     * Returns null when the target does not provide the Redis repository or ext-redis is missing.
     */
    public function createRedisRepository(string $host, int $port, string $sessionId, string $keyPrefix): ?object;

    public function connect(object $client, bool $cleanSession = false): void;

    public function disconnect(object $client): void;

    public function publish(object $client, string $topic, string $message, int $qualityOfService): void;

    public function subscribe(object $client, string $topicFilter, callable $callback, int $qualityOfService): void;

    public function loopOnce(object $client, float $loopStartedAt, bool $allowSleep = false): void;

    public function loop(object $client, bool $allowSleep = false, bool $exitWhenQueuesEmpty = false, ?int $queueWaitLimit = null): void;

    public function interrupt(object $client): void;

    public function isConnected(object $client): bool;

    public function getHost(object $client): string;

    public function getPort(object $client): int;

    public function getReceivedBytes(object $client): int;

    public function getSentBytes(object $client): int;
}
