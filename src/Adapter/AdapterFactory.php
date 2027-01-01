<?php

declare(strict_types=1);

namespace PhpMqtt\Benchmarks\Adapter;

/**
 * Selects the adapter matching the target client installed in the worker process.
 */
final class AdapterFactory
{
    public static function detect(string $host, int $port): TargetAdapter
    {
        if (!class_exists(\PhpMqtt\Client\Mqtt3Client::class)) {
            throw new \RuntimeException('No php-mqtt/client target is loaded (PhpMqtt\\Client\\Mqtt3Client not found).');
        }

        if (class_exists(\PhpMqtt\Client\Endpoint::class)
            && method_exists(\PhpMqtt\Client\Mqtt3Client::class, 'getEndpoint')
        ) {
            return new V4Adapter($host, $port);
        }

        return new V3Adapter($host, $port);
    }
}
