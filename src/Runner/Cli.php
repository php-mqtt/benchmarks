<?php

declare(strict_types=1);

namespace PhpMqtt\Benchmarks\Runner;

use PhpMqtt\Benchmarks\Report\MarkdownRenderer;
use PhpMqtt\Benchmarks\Report\ReportBuilder;
use PhpMqtt\Benchmarks\Scenario\ScenarioRegistry;
use PhpMqtt\Benchmarks\Support\ProcessRunner;
use PhpMqtt\Benchmarks\Target\Target;
use PhpMqtt\Benchmarks\Target\TargetInstaller;

/**
 * Command line entry point for local runs and the manual GitHub Actions workflow.
 */
final class Cli
{
    /**
     * @param list<string> $argv
     */
    public static function main(array $argv): int
    {
        $args = array_slice($argv, 1);
        $command = $args[0] ?? 'help';
        $rest = array_slice($args, 1);

        try {
            return match ($command) {
                'compare' => self::compare($rest),
                'micro' => self::micro($rest),
                'list', 'list-scenarios' => self::listScenarios(),
                'help', '--help', '-h' => self::help(),
                default => self::fail(sprintf("Unknown command [%s]. Run `bin/benchmark help`.", $command)),
            };
        } catch (\Throwable $exception) {
            return self::fail($exception->getMessage());
        }
    }

    private static function help(): int
    {
        echo <<<'TXT'
php-mqtt/benchmarks

Usage:
  php bin/benchmark compare --base=<ref> --head=<ref> [options]
  php bin/benchmark micro --ref=<ref> [options]
  php bin/benchmark list

compare options:
  --base=<ref>              Base target ref (tag, branch, commit, or pr/<number>)
  --head=<ref>              Head target ref (tag, branch, commit, or pr/<number>)
  --extra-target=<label>=<ref>  Additional target (repeatable)
  --repo=<url>              php-mqtt/client repository (default https://github.com/php-mqtt/client.git)
  --runs=<blocks>           Number of serial ABBA/BAAB blocks (default 2 => 4 samples per target)
  --scenarios=<a,b|csv>     Scenarios to run (default all)
  --soak-seconds=<n>        broker_soak measured duration in seconds (default 15)
  --param=<scenario.key=value>  Override a scenario parameter (repeatable, value parsed as JSON when possible)
  --output-dir=<path>       Report directory (default results/<run-id>)
  --work-dir=<path>         Isolated target workspaces (default work/<run-id>)
  --broker-image=<image>    Pinned Mosquitto image (default eclipse-mosquitto:2.0.18)
  --broker-host=<host>      Use an external broker instead of Docker
  --broker-port=<port>      External broker port (default 1883)
  --skip-broker             Exclude broker_soak
  --redis-host=<host>       Run RedisRepository benchmark against this Redis server
  --redis-port=<port>       Redis port (default 6379)
  --php=<binary>            PHP binary used for every worker (default current PHP_BINARY)
  --fail-on-regression=0|1  Exit non-zero on large timing regressions (default 0; always flagged)
  --fail-on-invariant=0|1   Exit non-zero on invariant failures/errors (default 1)

micro options:
  --ref=<ref>               Target ref to benchmark with PHPBench
  --repo=<url>              php-mqtt/client repository
  --work-dir=<path>         Isolated target workspace
  --output-dir=<path>       Output directory for PHPBench results
TXT;
        echo "\n";

        return 0;
    }

    private static function listScenarios(): int
    {
        foreach (ScenarioRegistry::all() as $scenario) {
            echo $scenario->name() . ': ' . $scenario->description() . "\n";
            echo '  defaults: ' . json_encode($scenario->defaultParameters(), JSON_UNESCAPED_SLASHES) . "\n";
            foreach ($scenario->metricDefinitions() as $name => $definition) {
                printf(
                    "  metric: %-42s unit=%-10s higher_is_better=%s threshold=%s\n",
                    $name,
                    $definition->unit,
                    $definition->higherIsBetter ? 'yes' : 'no',
                    $definition->regressionThreshold === null ? 'none' : (string) $definition->regressionThreshold,
                );
            }
            echo "\n";
        }

        return 0;
    }

    /**
     * @param list<string> $args
     */
    private static function compare(array $args): int
    {
        $options = self::parseOptions($args, ['skip-broker']);

        $baseRef = self::option($options, 'base');
        $headRef = self::option($options, 'head');
        if ($baseRef === null || $headRef === null) {
            return self::fail('compare requires --base=<ref> and --head=<ref>.');
        }

        $repoUrl = self::option($options, 'repo', 'https://github.com/php-mqtt/client.git');
        $runs    = max(1, (int) self::option($options, 'runs', '2'));
        $soakSeconds = max(1, (int) self::option($options, 'soak-seconds', '15'));
        $phpBinary = self::option($options, 'php', PHP_BINARY);

        $requestedScenarios = self::option($options, 'scenarios', 'all');
        if ($requestedScenarios === 'all' || $requestedScenarios === '') {
            $scenarioNames = ScenarioRegistry::names();
        } else {
            $scenarioNames = array_values(array_filter(array_map('trim', explode(',', $requestedScenarios))));
            foreach ($scenarioNames as $scenarioName) {
                ScenarioRegistry::get($scenarioName);
            }
        }

        if (isset($options['skip-broker'])) {
            $scenarioNames = array_values(array_filter($scenarioNames, static fn (string $name): bool => $name !== 'broker_soak'));
        }

        if ($scenarioNames === []) {
            return self::fail('No scenarios selected.');
        }

        $extraTargets = [];
        foreach ($options['extra-target'] ?? [] as $extra) {
            if (!str_contains((string) $extra, '=')) {
                return self::fail('--extra-target must use the form <label>=<ref>.');
            }
            [$extraLabel, $extraRef] = explode('=', (string) $extra, 2);
            $extraLabel = trim($extraLabel);
            $extraRef   = trim($extraRef);
            if ($extraLabel === '' || $extraRef === '') {
                return self::fail('--extra-target must use the form <label>=<ref>.');
            }
            $extraTargets[$extraLabel] = $extraRef;
        }

        $targetSpecs = ['base' => $baseRef, 'head' => $headRef] + $extraTargets;
        if (count($targetSpecs) < 2) {
            return self::fail('compare requires at least two targets.');
        }

        // Parse per-scenario parameter overrides.
        $paramOverrides = [];
        foreach ($options['param'] ?? [] as $param) {
            $param = (string) $param;
            if (!str_contains($param, '=')) {
                return self::fail('--param must use the form <scenario.key=value>.');
            }
            [$key, $rawValue] = explode('=', $param, 2);
            if (!str_contains($key, '.')) {
                return self::fail('--param must use the form <scenario.key=value>.');
            }
            [$scenarioName, $paramKey] = explode('.', $key, 2);
            $decoded = json_decode($rawValue, true);
            $paramOverrides[$scenarioName][$paramKey] = json_last_error() === JSON_ERROR_NONE ? $decoded : $rawValue;
        }

        $redisHost = self::option($options, 'redis-host');
        $redisPort = self::option($options, 'redis-port');
        if ($redisHost !== null) {
            $paramOverrides['repository']['redis_host'] = $redisHost;
            if ($redisPort !== null) {
                $paramOverrides['repository']['redis_port'] = (int) $redisPort;
            }
        }

        $failOnRegression = self::boolOption($options, 'fail-on-regression', false, 'no-fail-on-regression');
        $failOnInvariant  = self::boolOption($options, 'fail-on-invariant', true, 'no-fail-on-invariant');

        $runId = gmdate('Ymd-His') . '-' . bin2hex(random_bytes(3));
        $root  = dirname(__DIR__, 2);
        $outputDir = self::option($options, 'output-dir', $root . '/results/' . $runId);
        $workDir   = self::option($options, 'work-dir', $root . '/work/' . $runId);
        $rawDir    = rtrim($outputDir, '/') . '/raw';

        foreach ([$outputDir, $rawDir, $workDir] as $dir) {
            if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
                return self::fail('Cannot create directory: ' . $dir);
            }
        }

        $iniFlags = self::loadIniFlags($root . '/config/php-benchmark.ini');
        $phpInfo  = self::probePhp($phpBinary, $iniFlags);

        $startedAt = gmdate('c');
        $startedMono = microtime(true);

        echo sprintf("Benchmark run %s\n", $runId);
        echo sprintf("  targets: %s\n", json_encode($targetSpecs, JSON_UNESCAPED_SLASHES));
        echo sprintf("  scenarios: %s\n", implode(', ', $scenarioNames));
        echo sprintf("  output: %s\n", $outputDir);

        // --- Install isolated target workspaces ---
        $installer = new TargetInstaller($repoUrl, $workDir);
        /** @var array<string, Target> $targets */
        $targets = [];
        foreach ($targetSpecs as $label => $ref) {
            echo sprintf("Installing target [%s] at ref [%s]...\n", $label, $ref);
            $targets[$label] = $installer->install($label, $ref);
            echo sprintf("  -> %s (%s)\n", $targets[$label]->commit, $targets[$label]->workspaceDir);
        }

        // --- Broker lifecycle ---
        $broker = null;
        $brokerHost = self::option($options, 'broker-host');
        $brokerPort = $brokerHost !== null ? (int) self::option($options, 'broker-port', '1883') : 1883;
        $brokerManager = null;
        $brokerContainer = null;

        try {
            if (in_array('broker_soak', $scenarioNames, true)) {
                if ($brokerHost !== null) {
                    $broker = [
                        'mode' => 'external',
                        'host' => $brokerHost,
                        'port' => $brokerPort,
                        'image' => 'external',
                        'digest' => null,
                    ];
                } else {
                    $brokerManager = new BrokerManager();
                    $broker = $brokerManager->start(
                        self::option($options, 'broker-image', BrokerManager::DEFAULT_IMAGE),
                        $root . '/config/mosquitto.conf',
                        $runId,
                    );
                    $brokerContainer = $broker['name'];
                    $broker['mode'] = 'docker';
                    $brokerHost = $broker['host'];
                    $brokerPort = $broker['port'];
                    echo sprintf("Broker container %s ready on %s:%d (%s)\n", $brokerContainer, $brokerHost, $brokerPort, $broker['image']);
                }
            }

            // --- Execute scenarios serially in balanced ABBA/BAAB order ---
            $labels = array_keys($targets);
            $runsData = [];
            $orderingBlocks = [];

            foreach ($scenarioNames as $scenarioName) {
                $scenario = ScenarioRegistry::get($scenarioName);
                $runsData[$scenarioName] = array_fill_keys($labels, []);

                for ($block = 0; $block < $runs; $block++) {
                    $forward = $labels;
                    $reverse = array_reverse($labels);
                    $order = $block % 2 === 0
                        ? array_merge($forward, $reverse)
                        : array_merge($reverse, $forward);
                    $orderingBlocks[] = $scenarioName . '#block' . $block . ': ' . implode(',', $order);

                    foreach ($order as $orderIndex => $label) {
                        $target = $targets[$label];
                        $parameters = self::buildScenarioParameters(
                            $scenarioName,
                            $scenario->defaultParameters(),
                            $paramOverrides,
                            $soakSeconds,
                            $runId,
                            $label,
                        );

                        $rawRelative = sprintf('raw/%s--%s--block%d-run%d.json', $scenarioName, $label, $block, $orderIndex);
                        $rawPath = rtrim($outputDir, '/') . '/' . $rawRelative;

                        $command = array_merge(
                            [$phpBinary],
                            self::iniArgs($iniFlags),
                            [
                                $root . '/bin/worker.php',
                                '--autoload=' . $target->vendorAutoload,
                                '--scenario=' . $scenarioName,
                                '--params=' . json_encode($parameters, JSON_UNESCAPED_SLASHES),
                                '--host=' . (string) ($brokerHost ?? '127.0.0.1'),
                                '--port=' . (string) ($brokerPort ?? 1883),
                                '--run-id=' . $runId,
                                '--target=' . $label,
                                '--work-dir=' . $workDir . '/worker',
                                '--out=' . $rawPath,
                            ],
                        );

                        $timeout = $scenarioName === 'broker_soak' ? $soakSeconds + 90.0 : 240.0;
                        $process = ProcessRunner::run($command, $root, null, $timeout);

                        $worker = null;
                        if (is_file($rawPath)) {
                            $decoded = json_decode((string) file_get_contents($rawPath), true);
                            if (is_array($decoded)) {
                                $worker = $decoded;
                            }
                        }

                        $record = [
                            'raw_file' => $rawRelative,
                            'exit_code' => $process['exit_code'],
                            'duration_seconds' => $process['duration_seconds'],
                            'worker' => $worker,
                        ];
                        if ($process['exit_code'] !== 0 && trim($process['stderr']) !== '') {
                            $record['stderr'] = substr($process['stderr'], -4000);
                        }
                        $runsData[$scenarioName][$label][] = $record;

                        $state = ($process['exit_code'] === 0 && is_array($worker) && empty($worker['error'])) ? 'ok' : 'FAILED';
                        $detail = is_array($worker) && !empty($worker['error']) ? ' — ' . $worker['error']['message'] : '';
                        echo sprintf(
                            "  %-22s %-6s block %d/%d #%d: %s (%.2fs)%s\n",
                            $scenarioName,
                            $label,
                            $block + 1,
                            $runs,
                            $orderIndex + 1,
                            $state,
                            $process['duration_seconds'],
                            $detail,
                        );
                    }
                }
            }

            // --- Assemble metadata ---
            $targetMeta = [];
            foreach ($targets as $label => $target) {
                $entry = $target->toArray();
                $entry['adapter'] = null;
                $entry['client_class_file'] = null;
                foreach ($runsData as $scenarioRuns) {
                    foreach ($scenarioRuns[$label] ?? [] as $record) {
                        if (is_array($record['worker'])) {
                            $entry['adapter'] = $record['worker']['adapter'] ?? $entry['adapter'];
                            $entry['client_class_file'] = $record['worker']['client_class_file'] ?? $entry['client_class_file'];
                            break 2;
                        }
                    }
                }
                $targetMeta[$label] = $entry;
            }

            $finishedAt = gmdate('c');
            $meta = [
                'run_id' => $runId,
                'started_at' => $startedAt,
                'finished_at' => $finishedAt,
                'duration_seconds' => microtime(true) - $startedMono,
                'repository' => $repoUrl,
                'base_label' => 'base',
                'targets' => $targetMeta,
                'scenario_names' => $scenarioNames,
                'runs' => $runs,
                'ordering_blocks' => $orderingBlocks,
                'ordering_description' => ['ABBA' . ($runs > 1 ? ' / BAAB' : '') . ' serial blocks'],
                'broker' => $broker,
                'php' => $phpInfo,
                'fail_on_regression' => $failOnRegression,
                'fail_on_invariant' => $failOnInvariant,
                'output_dir' => $outputDir,
            ];

            $report = (new ReportBuilder())->build($meta, $runsData);
            $json = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
            if ($json === false) {
                throw new \RuntimeException('Could not encode report JSON: ' . json_last_error_msg());
            }
            file_put_contents(rtrim($outputDir, '/') . '/report.json', $json . "\n");

            $markdown = (new MarkdownRenderer())->render($report);
            file_put_contents(rtrim($outputDir, '/') . '/report.md', $markdown);

            echo "\nReport written to:\n  " . rtrim($outputDir, '/') . "/report.md\n  " . rtrim($outputDir, '/') . "/report.json\n";

            $summary = $report['summary'];
            echo sprintf(
                "Summary: status=%s, errors=%d, invariant_failures=%d, regressions=%d\n",
                $summary['status'],
                count($summary['errors']),
                count($summary['invariant_failures']),
                count($summary['regressions']),
            );
            foreach ($summary['invariant_failures'] as $failure) {
                echo sprintf("  INVARIANT FAIL %s/%s/%s: %s\n", $failure['scenario'], $failure['target'], $failure['invariant'], $failure['detail']);
            }
            foreach ($summary['regressions'] as $regression) {
                echo sprintf(
                    "  REGRESSION %s/%s/%s: %+.1f%%\n",
                    $regression['scenario'],
                    $regression['target'],
                    $regression['metric'],
                    $regression['delta_percent'],
                );
            }

            $invariantFailed = $summary['invariant_failures'] !== [] || $summary['errors'] !== [];
            if ($invariantFailed && $failOnInvariant) {
                return 2;
            }
            if ($summary['regressions'] !== [] && $failOnRegression) {
                return 1;
            }

            return 0;
        } finally {
            if ($brokerManager !== null && $brokerContainer !== null) {
                $brokerManager->stop($brokerContainer);
            }
            // If broker_soak was not requested, reuse variables initialized above as null.
            unset($brokerManager, $brokerContainer);
        }
    }

    /**
     * @param array<string, mixed> $defaults
     * @param array<string, array<string, mixed>> $overrides
     * @return array<string, mixed>
     */
    private static function buildScenarioParameters(
        string $scenarioName,
        array $defaults,
        array $overrides,
        int $soakSeconds,
        string $runId,
        string $label,
    ): array {
        $parameters = $defaults;

        if ($scenarioName === 'broker_soak') {
            $parameters['duration_seconds'] = $soakSeconds;
        }

        foreach ($overrides[$scenarioName] ?? [] as $key => $value) {
            $parameters[$key] = $value;
        }

        $parameters['topic_prefix'] = sprintf('php-mqtt-benchmarks/%s/%s/%s', $runId, $label, $scenarioName);

        return $parameters;
    }

    /**
     * @return array<string, list<string|true>>
     */
    private static function parseOptions(array $args, array $flagOptions): array
    {
        $options = [];
        $count = count($args);
        for ($i = 0; $i < $count; $i++) {
            $arg = $args[$i];
            if (!str_starts_with($arg, '--')) {
                continue;
            }
            $arg = substr($arg, 2);
            if (str_contains($arg, '=')) {
                [$key, $value] = explode('=', $arg, 2);
                $options[$key][] = $value;
                continue;
            }
            if (in_array($arg, $flagOptions, true)) {
                $options[$arg][] = true;
                continue;
            }
            if ($i + 1 < $count && !str_starts_with($args[$i + 1], '--')) {
                $options[$arg][] = $args[++$i];
                continue;
            }
            $options[$arg][] = true;
        }

        return $options;
    }

    /**
     * @param array<string, list<string|true>> $options
     */
    private static function option(array $options, string $name, ?string $default = null): ?string
    {
        if (!isset($options[$name]) || $options[$name] === []) {
            return $default;
        }

        $value = $options[$name][count($options[$name]) - 1];

        return $value === true ? $default : (string) $value;
    }

    /**
     * @param array<string, list<string|true>> $options
     */
    private static function boolOption(array $options, string $name, bool $default, ?string $negativeFlag = null): bool
    {
        if ($negativeFlag !== null && isset($options[$negativeFlag])) {
            return false;
        }
        if (!isset($options[$name])) {
            return $default;
        }
        $value = $options[$name][count($options[$name]) - 1];
        if ($value === true) {
            return true;
        }

        return !in_array(strtolower((string) $value), ['0', 'false', 'no', 'off'], true);
    }

    /**
     * @return array<string, string>
     */
    private static function loadIniFlags(string $path): array
    {
        if (!is_file($path)) {
            return [
                'memory_limit' => '-1',
                'opcache.enable_cli' => '1',
                'xdebug.mode' => 'off',
            ];
        }

        $flags = [];
        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, ';') || str_starts_with($line, '#')) {
                continue;
            }
            if (!str_contains($line, '=')) {
                continue;
            }
            [$key, $value] = explode('=', $line, 2);
            $flags[trim($key)] = trim($value);
        }

        return $flags;
    }

    /**
     * @param array<string, string> $flags
     * @return list<string>
     */
    private static function iniArgs(array $flags): array
    {
        $args = [];
        foreach ($flags as $key => $value) {
            $args[] = '-d';
            $args[] = $key . '=' . $value;
        }

        return $args;
    }

    /**
     * @param array<string, string> $iniFlags
     * @return array<string, mixed>
     */
    private static function probePhp(string $phpBinary, array $iniFlags): array
    {
        $probe = 'echo json_encode(["version" => PHP_VERSION, "binary" => PHP_BINARY, '
            . '"opcache_enable_cli" => ini_get("opcache.enable_cli"), '
            . '"xdebug_mode" => ini_get("xdebug.mode"), '
            . '"memory_limit" => ini_get("memory_limit"), '
            . '"pdo_sqlite" => extension_loaded("pdo_sqlite") ? "yes" : "no", '
            . '"redis" => extension_loaded("redis") ? "yes" : "no"]);';

        $result = ProcessRunner::run(array_merge([$phpBinary], self::iniArgs($iniFlags), ['-r', $probe]), null, null, 30.0);
        $decoded = $result['exit_code'] === 0 ? json_decode($result['stdout'], true) : null;

        if (!is_array($decoded)) {
            $decoded = [
                'version' => PHP_VERSION,
                'binary' => $phpBinary,
                'opcache_enable_cli' => 'unknown',
                'xdebug_mode' => 'unknown',
                'memory_limit' => 'unknown',
                'pdo_sqlite' => 'unknown',
                'redis' => 'unknown',
            ];
        }

        $decoded['ini_flags'] = [];
        foreach ($iniFlags as $key => $value) {
            $decoded['ini_flags'][] = $key . '=' . $value;
        }

        return $decoded;
    }

    /**
     * @param list<string> $args
     */
    private static function micro(array $args): int
    {
        $options = self::parseOptions($args, []);
        $ref = self::option($options, 'ref');
        if ($ref === null) {
            return self::fail('micro requires --ref=<ref>.');
        }

        $root  = dirname(__DIR__, 2);
        $repoUrl = self::option($options, 'repo', 'https://github.com/php-mqtt/client.git');
        $runId = gmdate('Ymd-His') . '-' . bin2hex(random_bytes(3));
        $workDir = self::absolutePath(self::option($options, 'work-dir', $root . '/work/micro-' . $runId), $root);
        $outputDir = self::absolutePath(self::option($options, 'output-dir', $root . '/results/micro-' . $runId), $root);

        if (!is_file($root . '/micro/vendor/autoload.php')) {
            return self::fail('PHPBench is not installed. Run `composer install -d micro` in the benchmark repository first.');
        }

        foreach ([$workDir, $outputDir] as $dir) {
            if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
                return self::fail('Cannot create directory: ' . $dir);
            }
        }

        $installer = new TargetInstaller($repoUrl, $workDir . '/ref-' . substr(sha1($ref . '|' . $repoUrl), 0, 10));
        echo sprintf("Installing target [%s]...\n", $ref);
        $target = $installer->install('target', $ref);
        echo sprintf("  -> %s (%s)\n", $target->commit, $target->workspaceDir);

        $bootstrap = $outputDir . '/bootstrap.php';
        $bootstrapCode = "<?php\n\nrequire_once " . var_export($target->vendorAutoload, true) . ";\n"
            . "require_once " . var_export($root . '/micro/vendor/autoload.php', true) . ";\n";
        file_put_contents($bootstrap, $bootstrapCode);

        $config = $outputDir . '/phpbench.json';
        $configData = [
            'runner.bootstrap' => $bootstrap,
            'runner.path' => $root . '/micro/src',
            'runner.time_unit' => 'microseconds',
            'runner.iterations' => [3],
            'runner.revs' => [50],
            'runner.warmup' => 1,
        ];
        file_put_contents($config, json_encode($configData, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

        $phpBinary = self::option($options, 'php', PHP_BINARY);
        $command = [
            $phpBinary,
            $root . '/micro/vendor/bin/phpbench',
            'run',
            $root . '/micro/src',
            '--config=' . $config,
            '--working-dir=' . $root . '/micro',
            '--php-binary=' . $phpBinary,
            '--php-config=' . json_encode(['xdebug.mode' => 'off', 'opcache.enable_cli' => '1', 'memory_limit' => '-1']),
            '--report=default',
            '--output=console',
            '--dump-file=' . $outputDir . '/phpbench.xml',
        ];
        $result = ProcessRunner::run($command, $root . '/micro', null, 600.0);
        echo $result['stdout'];
        file_put_contents($outputDir . '/phpbench.txt', $result['stdout']);
        if ($result['exit_code'] !== 0) {
            fwrite(STDERR, $result['stderr']);
            return 2;
        }

        echo "\nMicrobenchmark output written to " . $outputDir . "\n";

        return 0;
    }

    private static function absolutePath(string $path, string $root): string
    {
        if (str_starts_with($path, '/')) {
            return rtrim($path, '/');
        }

        return rtrim($root . '/' . $path, '/');
    }

    private static function fail(string $message): int
    {
        fwrite(STDERR, 'Error: ' . $message . "\n");

        return 2;
    }
}
