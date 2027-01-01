<?php

declare(strict_types=1);

namespace PhpMqtt\Benchmarks\Scenario;

use PhpMqtt\Benchmarks\Adapter\TargetAdapter;

/**
 * Per-invocation context passed to scenarios inside a target worker process.
 */
final class ScenarioContext
{
    /**
     * @param array<string, mixed> $parameters
     */
    public function __construct(
        public readonly TargetAdapter $adapter,
        public readonly string $host,
        public readonly int $port,
        public readonly array $parameters,
        public readonly string $runId,
        public readonly string $targetLabel,
        public readonly string $workDir,
    ) {
    }

    public function parameter(string $name, mixed $default = null): mixed
    {
        return array_key_exists($name, $this->parameters) ? $this->parameters[$name] : $default;
    }

    public function intParameter(string $name, int $default): int
    {
        return (int) $this->parameter($name, $default);
    }

    public function stringParameter(string $name, string $default): string
    {
        return (string) $this->parameter($name, $default);
    }
}
