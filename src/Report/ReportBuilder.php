<?php

declare(strict_types=1);

namespace PhpMqtt\Benchmarks\Report;

use PhpMqtt\Benchmarks\Scenario\MetricDefinition;
use PhpMqtt\Benchmarks\Scenario\ScenarioRegistry;
use PhpMqtt\Benchmarks\Support\Stats;

/**
 * Aggregates raw worker results into medians/spreads, invariant verdicts and regression flags.
 */
final class ReportBuilder
{
    /**
     * @param array<string, mixed> $meta
     * @param array<string, array<string, list<array{raw_file: string, exit_code: int, duration_seconds: float, worker: ?array<string, mixed>}>>> $runs
     * @return array<string, mixed>
     */
    public function build(array $meta, array $runs): array
    {
        $targetLabels = array_keys($meta['targets']);
        $baseLabel    = (string) $meta['base_label'];
        $scenarioNames = $meta['scenario_names'];

        $scenarioReports = [];
        $invariantFailures = [];
        $regressions = [];
        $errors = [];

        foreach ($scenarioNames as $scenarioName) {
            $scenario     = ScenarioRegistry::get($scenarioName);
            $definitions  = $scenario->metricDefinitions();
            $scenarioRuns = $runs[$scenarioName] ?? [];

            $metricsReport    = [];
            $invariantsReport = [];
            $comparisons      = [];

            foreach ($definitions as $metricName => $definition) {
                $metricsReport[$metricName] = [
                    'label' => $definition->label(),
                    'unit' => $definition->unit,
                    'higher_is_better' => $definition->higherIsBetter,
                    'regression_threshold' => $definition->regressionThreshold,
                    'targets' => [],
                ];
            }

            foreach ($targetLabels as $label) {
                $records = $scenarioRuns[$label] ?? [];
                $valuesByMetric = [];
                $invariantRuns  = [];
                $targetErrors   = [];

                foreach ($records as $runIndex => $record) {
                    $worker = $record['worker'];
                    $completed = $record['exit_code'] === 0 && is_array($worker) && empty($worker['error']) && isset($worker['result']) && is_array($worker['result']);

                    if ($completed) {
                        foreach ($worker['result']['metrics'] as $metricName => $value) {
                            if (is_int($value) || is_float($value)) {
                                $valuesByMetric[$metricName][] = (float) $value;
                            }
                        }

                        $invariantRuns['worker_completed'][] = [
                            'run' => $runIndex,
                            'passed' => true,
                            'detail' => sprintf('Worker completed in %.2fs.', $record['duration_seconds']),
                        ];

                        foreach ($worker['result']['invariants'] as $invariant) {
                            $name = (string) ($invariant['name'] ?? 'unnamed');
                            $invariantRuns[$name][] = [
                                'run' => $runIndex,
                                'passed' => (bool) ($invariant['passed'] ?? false),
                                'detail' => (string) ($invariant['detail'] ?? ''),
                            ];
                        }
                    } else {
                        $message = is_array($worker) && !empty($worker['error'])
                            ? sprintf('%s: %s', $worker['error']['class'] ?? 'Error', $worker['error']['message'] ?? 'Unknown worker error')
                            : sprintf('Worker exited with code %d (no valid result).', $record['exit_code']);

                        if (is_array($worker) && !empty($worker['error']['trace'])) {
                            $targetErrors[] = [
                                'run' => $runIndex,
                                'message' => $message,
                                'trace' => (string) $worker['error']['trace'],
                            ];
                        } else {
                            $targetErrors[] = ['run' => $runIndex, 'message' => $message];
                        }

                        $invariantRuns['worker_completed'][] = [
                            'run' => $runIndex,
                            'passed' => false,
                            'detail' => $message,
                        ];
                    }
                }

                if ($records === []) {
                    $message = 'No worker results recorded for this target.';
                    $targetErrors[] = ['run' => null, 'message' => $message];
                    $invariantRuns['worker_completed'][] = ['run' => null, 'passed' => false, 'detail' => $message];
                }

                foreach ($targetErrors as $error) {
                    $errors[] = [
                        'scenario' => $scenarioName,
                        'target' => $label,
                        'run' => $error['run'],
                        'message' => $error['message'],
                    ];
                }

                // Aggregate metric values.
                foreach ($valuesByMetric as $metricName => $values) {
                    if (!isset($metricsReport[$metricName])) {
                        $definition = new MetricDefinition($metricName, '', true, null);
                        $metricsReport[$metricName] = [
                            'label' => $definition->label(),
                            'unit' => '',
                            'higher_is_better' => true,
                            'regression_threshold' => null,
                            'targets' => [],
                        ];
                    }

                    $metricsReport[$metricName]['targets'][$label] = [
                        'available' => true,
                        'median' => Stats::median($values),
                        'mad' => Stats::medianAbsoluteDeviation($values),
                        'relative_mad' => Stats::relativeMad($values),
                        'min' => min($values),
                        'max' => max($values),
                        'samples' => count($values),
                        'values' => $values,
                    ];
                }

                foreach ($metricsReport as $metricName => &$metricEntry) {
                    if (!isset($metricEntry['targets'][$label])) {
                        $metricEntry['targets'][$label] = ['available' => false, 'samples' => 0];
                    }
                }
                unset($metricEntry);

                // Aggregate invariants.
                foreach ($invariantRuns as $invariantName => $entries) {
                    $passed = true;
                    $details = [];
                    foreach ($entries as $entry) {
                        if (!$entry['passed']) {
                            $passed = false;
                        }
                        $details[] = $entry;
                    }

                    $invariantsReport[] = [
                        'target' => $label,
                        'name' => $invariantName,
                        'passed' => $passed,
                        'details' => $details,
                    ];

                    if (!$passed) {
                        $failedDetail = '';
                        foreach ($details as $detail) {
                            if (!$detail['passed']) {
                                $failedDetail = $detail['detail'];
                                break;
                            }
                        }
                        $invariantFailures[] = [
                            'scenario' => $scenarioName,
                            'target' => $label,
                            'invariant' => $invariantName,
                            'detail' => $failedDetail,
                        ];
                    }
                }
            }

            // Compare every non-base target against the base target.
            foreach ($targetLabels as $label) {
                if ($label === $baseLabel) {
                    continue;
                }

                $comparisons[$label] = [];
                foreach ($metricsReport as $metricName => $metricEntry) {
                    $baseStats   = $metricEntry['targets'][$baseLabel] ?? null;
                    $targetStats = $metricEntry['targets'][$label] ?? null;

                    if (empty($baseStats['available']) || empty($targetStats['available']) || $baseStats['median'] == 0.0) {
                        $comparisons[$label][$metricName] = [
                            'comparable' => false,
                            'status' => 'not-comparable',
                        ];
                        continue;
                    }

                    $baseMedian   = (float) $baseStats['median'];
                    $targetMedian = (float) $targetStats['median'];
                    $delta        = ($targetMedian - $baseMedian) / abs($baseMedian);
                    $ratio        = $targetMedian / $baseMedian;
                    $threshold    = $metricEntry['regression_threshold'];
                    $higherBetter = (bool) $metricEntry['higher_is_better'];

                    $status = 'ok';
                    if ($threshold !== null) {
                        if ($higherBetter) {
                            if ($delta < -$threshold) {
                                $status = 'regression';
                            } elseif ($delta > $threshold) {
                                $status = 'improved';
                            }
                        } else {
                            if ($delta > $threshold) {
                                $status = 'regression';
                            } elseif ($delta < -$threshold) {
                                $status = 'improved';
                            }
                        }
                    } else {
                        $status = 'not-evaluated';
                    }

                    $comparison = [
                        'comparable' => true,
                        'base_median' => $baseMedian,
                        'target_median' => $targetMedian,
                        'delta_fraction' => $delta,
                        'delta_percent' => $delta * 100.0,
                        'ratio' => $ratio,
                        'threshold' => $threshold,
                        'status' => $status,
                    ];
                    $comparisons[$label][$metricName] = $comparison;

                    if ($status === 'regression') {
                        $regressions[] = [
                            'scenario' => $scenarioName,
                            'target' => $label,
                            'metric' => $metricName,
                            'base_median' => $baseMedian,
                            'target_median' => $targetMedian,
                            'delta_percent' => $delta * 100.0,
                            'threshold' => $threshold,
                        ];
                    }
                }
            }

            $scenarioReports[$scenarioName] = [
                'description' => $scenario->description(),
                'metrics' => $metricsReport,
                'comparisons' => $comparisons,
                'invariants' => $invariantsReport,
            ];
        }

        $status = 'pass';
        if ($errors !== [] || $invariantFailures !== []) {
            $status = 'invariant_failure';
        } elseif ($regressions !== []) {
            $status = 'regression';
        }

        return [
            'schema_version' => 1,
            'run_id' => $meta['run_id'],
            'generated_at' => gmdate('c'),
            'meta' => $meta,
            'scenarios' => $scenarioReports,
            'summary' => [
                'status' => $status,
                'invariant_failures' => $invariantFailures,
                'regressions' => $regressions,
                'errors' => $errors,
            ],
        ];
    }
}
