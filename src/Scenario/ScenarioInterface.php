<?php

declare(strict_types=1);

namespace PhpMqtt\Benchmarks\Scenario;

interface ScenarioInterface
{
    public function name(): string;

    public function description(): string;

    /**
     * @return array<string, MetricDefinition>
     */
    public function metricDefinitions(): array;

    /**
     * @return array<string, mixed>
     */
    public function defaultParameters(): array;

    public function run(ScenarioContext $context): ScenarioResult;
}
