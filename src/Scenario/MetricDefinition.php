<?php

declare(strict_types=1);

namespace PhpMqtt\Benchmarks\Scenario;

/**
 * Describes a reported metric and how it should be compared across targets.
 */
final class MetricDefinition
{
    public function __construct(
        public readonly string $name,
        public readonly string $unit,
        public readonly bool $higherIsBetter,
        public readonly ?float $regressionThreshold,
        public readonly string $label = '',
    ) {
    }

    public function label(): string
    {
        return $this->label !== '' ? $this->label : $this->name;
    }
}
