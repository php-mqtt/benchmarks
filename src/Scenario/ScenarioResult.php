<?php

declare(strict_types=1);

namespace PhpMqtt\Benchmarks\Scenario;

/**
 * Result of a single scenario invocation in a worker subprocess.
 */
final class ScenarioResult
{
    /**
     * @param array<string, float|int> $metrics
     * @param list<array{name: string, passed: bool, detail: string, actual?: mixed, threshold?: mixed}> $invariants
     * @param array<string, mixed> $details
     */
    public function __construct(
        public readonly array $metrics,
        public readonly array $invariants = [],
        public readonly array $details = [],
    ) {
    }
}
