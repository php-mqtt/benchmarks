<?php

declare(strict_types=1);

namespace PhpMqtt\Benchmarks\Report;

/**
 * Renders the aggregated comparison report as Markdown.
 */
final class MarkdownRenderer
{
    /**
     * @param array<string, mixed> $report
     */
    public function render(array $report): string
    {
        $meta   = $report['meta'];
        $labels = array_keys($meta['targets']);
        $base   = (string) $meta['base_label'];

        $lines   = [];
        $lines[] = '# php-mqtt/client benchmark comparison: ' . $this->targetTitle($meta, $base) . ' vs ' . implode(', ', array_map(
            fn (string $label): string => $this->targetTitle($meta, $label),
            array_values(array_filter($labels, static fn (string $label): bool => $label !== $base)),
        ));
        $lines[] = '';
        $lines[] = sprintf('**Overall status:** `%s` — generated %s.', $report['summary']['status'], $report['generated_at']);
        $lines[] = '';

        // Summary of flagged items.
        $lines[] = '## Summary';
        $lines[] = '';
        if ($report['summary']['errors'] === [] && $report['summary']['invariant_failures'] === [] && $report['summary']['regressions'] === []) {
            $lines[] = 'No invariant failures and no large performance regressions were detected.';
        } else {
            if ($report['summary']['errors'] !== []) {
                $lines[] = '### Worker errors';
                $lines[] = '';
                foreach ($report['summary']['errors'] as $error) {
                    $lines[] = sprintf('- `%s` / `%s` (run %s): %s', $error['scenario'], $error['target'], $error['run'] ?? '-', $error['message']);
                }
                $lines[] = '';
            }
            if ($report['summary']['invariant_failures'] !== []) {
                $lines[] = '### Invariant failures';
                $lines[] = '';
                foreach ($report['summary']['invariant_failures'] as $failure) {
                    $lines[] = sprintf('- `%s` / `%s` / `%s`: %s', $failure['scenario'], $failure['target'], $failure['invariant'], $failure['detail']);
                }
                $lines[] = '';
            }
            if ($report['summary']['regressions'] !== []) {
                $lines[] = '### Large performance regressions';
                $lines[] = '';
                foreach ($report['summary']['regressions'] as $regression) {
                    $lines[] = sprintf(
                        '- `%s` / `%s` / `%s`: %s → %s (%+.1f%%, threshold %.0f%%).',
                        $regression['scenario'],
                        $regression['target'],
                        $regression['metric'],
                        $this->formatNumber($regression['base_median']),
                        $this->formatNumber($regression['target_median']),
                        $regression['delta_percent'],
                        $regression['threshold'] * 100.0,
                    );
                }
                $lines[] = '';
            }
        }

        // Environment and targets.
        $lines[] = '## Environment';
        $lines[] = '';
        $lines[] = '| Item | Value |';
        $lines[] = '| --- | --- |';
        $lines[] = sprintf('| Run ID | `%s` |', $meta['run_id']);
        $lines[] = sprintf('| Started / finished | %s / %s (%.1fs) |', $meta['started_at'], $meta['finished_at'], $meta['duration_seconds']);
        $php = $meta['php'];
        $lines[] = sprintf('| PHP | %s (`%s`) |', $php['version'] ?? PHP_VERSION, $php['binary'] ?? PHP_BINARY);
        $lines[] = sprintf('| PHP ini flags | `%s` |', implode(' ', $php['ini_flags'] ?? []));
        $lines[] = sprintf('| opcache / xdebug | opcache.enable_cli=%s, xdebug.mode=%s, memory_limit=%s |', $php['opcache_enable_cli'] ?? '?', $php['xdebug_mode'] ?: 'n/a', $php['memory_limit'] ?? '?');
        $lines[] = sprintf('| Extensions | pdo_sqlite=%s, redis=%s |', $php['pdo_sqlite'] ?? '?', $php['redis'] ?? '?');
        if (isset($meta['broker'])) {
            $broker = $meta['broker'];
            $lines[] = sprintf(
                '| Broker | %s (%s), image `%s`%s |',
                $broker['mode'] ?? 'docker',
                ($broker['host'] ?? '127.0.0.1') . ':' . ($broker['port'] ?? ''),
                $broker['image'] ?? 'n/a',
                !empty($broker['digest']) ? ', digest `' . $broker['digest'] . '`' : '',
            );
        } else {
            $lines[] = '| Broker | not used |';
        }
        $lines[] = sprintf('| Ordering | serial %s over %d block(s) |', implode(' / ', $meta['ordering_description'] ?? ['ABBA']), $meta['runs']);
        $lines[] = sprintf('| Regression flag threshold | per-metric, see tables (default 25–30%%); invariant failures always fail |');
        $lines[] = '';

        $lines[] = '## Targets';
        $lines[] = '';
        $lines[] = '| Label | Requested ref | Commit | Adapter | Client class file |';
        $lines[] = '| --- | --- | --- | --- | --- |';
        foreach ($labels as $label) {
            $target = $meta['targets'][$label];
            $lines[] = sprintf(
                '| %s | `%s` | `%s` | %s | `%s` |',
                $label,
                $target['requested_ref'],
                $target['commit'],
                $target['adapter'] ?? 'n/a',
                $target['client_class_file'] ?? 'n/a',
            );
        }
        $lines[] = '';

        foreach ($report['scenarios'] as $scenarioName => $scenario) {
            $lines[] = '## ' . $scenarioName;
            $lines[] = '';
            $lines[] = $scenario['description'];
            $lines[] = '';

            // Build dynamic header.
            $otherLabels = array_values(array_filter($labels, static fn (string $label): bool => $label !== $base));
            $header = ['Metric', 'Unit'];
            $align  = ['---', '---'];
            foreach ($labels as $label) {
                $header[] = $label . ' median (spread)';
                $align[]  = '---:';
            }
            foreach ($otherLabels as $label) {
                $header[] = 'Δ ' . $label . ' vs ' . $base;
                $align[]  = '---:';
            }
            $header[] = 'Status';
            $align[]  = '---';

            $lines[] = '| ' . implode(' | ', $header) . ' |';
            $lines[] = '| ' . implode(' | ', $align) . ' |';

            foreach ($scenario['metrics'] as $metricName => $metric) {
                $row = ['`' . $metricName . '`', $metric['unit']];
                foreach ($labels as $label) {
                    $stats = $metric['targets'][$label] ?? ['available' => false];
                    if (empty($stats['available'])) {
                        $row[] = 'n/a';
                    } else {
                        $spread = sprintf(
                            'MAD %s (%s), n=%d',
                            $this->formatNumber($stats['mad']),
                            $stats['relative_mad'] === null ? 'n/a' : sprintf('%.1f%% rel', $stats['relative_mad'] * 100.0),
                            $stats['samples'],
                        );
                        $row[] = sprintf('%s (%s)', $this->formatNumber($stats['median']), $spread);
                    }
                }

                $worstStatus = 'ok';
                foreach ($otherLabels as $label) {
                    $comparison = $scenario['comparisons'][$label][$metricName] ?? null;
                    if ($comparison === null || empty($comparison['comparable'])) {
                        $row[] = 'n/a';
                        continue;
                    }

                    $status = (string) $comparison['status'];
                    $deltaText = sprintf('%+.2f%%', $comparison['delta_percent']);
                    if ($status === 'regression') {
                        $row[] = '**' . $deltaText . '**';
                        $worstStatus = 'regression';
                    } elseif ($status === 'improved') {
                        $row[] = $deltaText . ' (improved)';
                        if ($worstStatus === 'ok') {
                            $worstStatus = 'improved';
                        }
                    } elseif ($status === 'not-evaluated') {
                        $row[] = $deltaText;
                    } else {
                        $row[] = $deltaText;
                    }
                }

                if ($worstStatus === 'regression') {
                    $row[] = '**REGRESSION**';
                } elseif ($worstStatus === 'improved') {
                    $row[] = 'improved';
                } else {
                    $row[] = 'ok';
                }
                $lines[] = '| ' . implode(' | ', $row) . ' |';
            }

            $lines[] = '';
            $lines[] = '### Invariants';
            $lines[] = '';
            $lines[] = '| Target | Invariant | Result | Details |';
            $lines[] = '| --- | --- | --- | --- |';
            foreach ($scenario['invariants'] as $invariant) {
                $passedCount = count(array_filter($invariant['details'], static fn (array $detail): bool => $detail['passed']));
                $totalCount  = count($invariant['details']);
                if ($invariant['passed']) {
                    $detailText = sprintf('%d/%d runs passed', $passedCount, $totalCount);
                    if ($totalCount > 0) {
                        $detailText .= ' — ' . $invariant['details'][$totalCount - 1]['detail'];
                    }
                } else {
                    $failedDetails = [];
                    foreach ($invariant['details'] as $detail) {
                        if (!$detail['passed']) {
                            $failedDetails[] = $detail['detail'];
                        }
                    }
                    $detailText = implode('<br>', array_unique($failedDetails));
                }
                $lines[] = sprintf(
                    '| %s | `%s` | %s | %s |',
                    $invariant['target'],
                    $invariant['name'],
                    $invariant['passed'] ? 'PASS' : '**FAIL**',
                    str_replace('|', '\\|', $detailText),
                );
            }
            $lines[] = '';
        }

        $lines[] = '## Notes';
        $lines[] = '';
        $lines[] = '- Results are produced from separate PHP subprocesses per target/scenario; two client versions are never loaded in one process.';
        $lines[] = '- Raw per-run worker JSON files live next to this report in `raw/`; the full machine-readable aggregate is `report.json`.';
        $lines[] = '- Timing comparisons use medians over serial ABBA/BAAB blocks. Flags are based on relative thresholds, never absolute time ceilings.';
        $lines[] = '- Invariant failures (leak/soak/scaling/receive checks) and worker errors always fail the comparison run; timing regressions are flagged and fail only when `--fail-on-regression=1` is enabled.';
        $lines[] = '';

        return implode("\n", $lines);
    }

    /**
     * @param array<string, mixed> $meta
     */
    private function targetTitle(array $meta, string $label): string
    {
        $target = $meta['targets'][$label] ?? null;
        if (!is_array($target)) {
            return $label;
        }

        return sprintf('%s (%s @ %s)', $label, $target['requested_ref'], substr((string) $target['commit'], 0, 12));
    }

    private function formatNumber(float|int $value): string
    {
        $absolute = abs((float) $value);
        if ($absolute === 0.0) {
            return '0';
        }
        if ($absolute >= 1000) {
            return number_format((float) $value, 0);
        }
        if ($absolute >= 1) {
            return number_format((float) $value, 2);
        }
        if ($absolute >= 0.001) {
            return number_format((float) $value, 4);
        }

        return sprintf('%.3e', $value);
    }
}
