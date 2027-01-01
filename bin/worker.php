#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * Target worker process.
 *
 * Launched by the orchestrator as a separate PHP subprocess per target/scenario. It loads
 * exactly one target php-mqtt/client installation (--autoload) plus the benchmark code, and
 * therefore never has two versions of the PhpMqtt\Client namespace in the same process.
 */

$options = getopt('', [
    'autoload:',
    'scenario:',
    'params:',
    'host::',
    'port::',
    'run-id:',
    'target:',
    'work-dir:',
    'out:',
]);

if (!isset($options['autoload'], $options['scenario'], $options['out'])) {
    fwrite(STDERR, "Usage: worker.php --autoload=<vendor/autoload.php> --scenario=<name> --out=<json> [--params=<json>] [--host=] [--port=] [--run-id=] [--target=] [--work-dir=]\n");
    exit(2);
}

$autoloadPath = (string) $options['autoload'];
if (!is_file($autoloadPath)) {
    fwrite(STDERR, sprintf("Target autoloader not found: %s\n", $autoloadPath));
    exit(2);
}

require_once $autoloadPath;
require_once dirname(__DIR__) . '/vendor/autoload.php';

use PhpMqtt\Benchmarks\Adapter\AdapterFactory;
use PhpMqtt\Benchmarks\Scenario\ScenarioContext;
use PhpMqtt\Benchmarks\Scenario\ScenarioRegistry;
use PhpMqtt\Benchmarks\Support\System;

$outPath = (string) $options['out'];
$outDir  = dirname($outPath);
if (!is_dir($outDir) && !mkdir($outDir, 0775, true) && !is_dir($outDir)) {
    fwrite(STDERR, sprintf("Cannot create output directory: %s\n", $outDir));
    exit(2);
}

$scenarioName = (string) $options['scenario'];
$targetLabel  = (string) ($options['target'] ?? 'target');
$runId        = (string) ($options['run-id'] ?? 'local');
$workDir      = (string) ($options['work-dir'] ?? dirname(__DIR__) . '/work/worker');
$host         = (string) ($options['host'] ?? '127.0.0.1');
$port         = (int) ($options['port'] ?? 1883);

if (!is_dir($workDir) && !mkdir($workDir, 0775, true) && !is_dir($workDir)) {
    fwrite(STDERR, sprintf("Cannot create work directory: %s\n", $workDir));
    exit(2);
}

$params = [];
if (isset($options['params']) && $options['params'] !== '') {
    $decoded = json_decode((string) $options['params'], true);
    if (!is_array($decoded)) {
        fwrite(STDERR, "The --params value must be a JSON object.\n");
        exit(2);
    }
    $params = $decoded;
}

$result = [
    'scenario' => $scenarioName,
    'target' => $targetLabel,
    'run_id' => $runId,
    'adapter' => null,
    'php' => System::phpRuntimeInfo(),
    'target_autoload' => $autoloadPath,
    'result' => null,
    'error' => null,
];

$exitCode = 0;

try {
    $scenario = ScenarioRegistry::get($scenarioName);
    $adapter  = AdapterFactory::detect($host, $port);

    $result['adapter'] = $adapter->name();
    $result['client_class_file'] = (new ReflectionClass(\PhpMqtt\Client\Mqtt3Client::class))->getFileName();

    $context = new ScenarioContext(
        $adapter,
        $host,
        $port,
        $params + $scenario->defaultParameters(),
        $runId,
        $targetLabel,
        $workDir,
    );

    $scenarioResult = $scenario->run($context);

    $result['result'] = [
        'metrics' => $scenarioResult->metrics,
        'invariants' => $scenarioResult->invariants,
        'details' => $scenarioResult->details,
    ];
} catch (\Throwable $exception) {
    $result['error'] = [
        'class' => $exception::class,
        'message' => $exception->getMessage(),
        'file' => $exception->getFile(),
        'line' => $exception->getLine(),
        'trace' => $exception->getTraceAsString(),
    ];
    $exitCode = 1;
}

$json = json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
if ($json === false) {
    fwrite(STDERR, 'Failed to encode worker result: ' . json_last_error_msg() . "\n");
    exit(2);
}

if (file_put_contents($outPath, $json . "\n") === false) {
    fwrite(STDERR, sprintf("Failed to write worker result to %s\n", $outPath));
    exit(2);
}

exit($exitCode);
