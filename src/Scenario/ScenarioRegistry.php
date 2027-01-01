<?php

declare(strict_types=1);

namespace PhpMqtt\Benchmarks\Scenario;

final class ScenarioRegistry
{
    /**
     * @return list<ScenarioInterface>
     */
    public static function all(): array
    {
        return [
            new LoopThroughputScenario(),
            new PendingQueueScenario(),
            new LeakMemoryScenario(),
            new RepositoryScenario(),
            new BrokerSoakScenario(),
        ];
    }

    /**
     * @return list<string>
     */
    public static function names(): array
    {
        return array_map(static fn (ScenarioInterface $scenario): string => $scenario->name(), self::all());
    }

    public static function get(string $name): ScenarioInterface
    {
        foreach (self::all() as $scenario) {
            if ($scenario->name() === $name) {
                return $scenario;
            }
        }

        throw new \InvalidArgumentException(sprintf(
            'Unknown scenario [%s]. Available scenarios: %s.',
            $name,
            implode(', ', self::names()),
        ));
    }
}
