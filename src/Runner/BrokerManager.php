<?php

declare(strict_types=1);

namespace PhpMqtt\Benchmarks\Runner;

use PhpMqtt\Benchmarks\Support\ProcessRunner;

/**
 * Starts and stops a pinned Mosquitto broker container for the broker soak scenario.
 */
final class BrokerManager
{
    public const DEFAULT_IMAGE = 'eclipse-mosquitto:2.0.18';

    /**
     * @return array{name: string, host: string, port: int, image: string, digest: ?string}
     */
    public function start(string $image, string $configPath, string $runId): array
    {
        if (!is_file($configPath)) {
            throw new \RuntimeException('Mosquitto configuration not found: ' . $configPath);
        }

        $dockerCheck = ProcessRunner::run(['docker', 'version', '--format', '{{.Server.Version}}'], null, null, 30.0);
        if ($dockerCheck['exit_code'] !== 0) {
            throw new \RuntimeException(sprintf(
                "Docker is not available; cannot start the broker soak broker. Pass --broker-host/--broker-port to use an external broker or exclude broker_soak.\n%s",
                trim($dockerCheck['stderr']),
            ));
        }

        $name = 'php-mqtt-bench-' . substr(hash('sha256', $runId . '-' . getmypid()), 0, 12);
        $result = ProcessRunner::run([
            'docker', 'run', '-d', '--rm',
            '--name', $name,
            '-p', '127.0.0.1:0:1883',
            '-v', realpath($configPath) . ':/mosquitto/config/mosquitto.conf:ro',
            $image,
        ], null, null, 300.0);

        if ($result['exit_code'] !== 0) {
            throw new \RuntimeException(sprintf(
                "Could not start broker container %s (%s):\n%s",
                $name,
                $image,
                trim($result['stderr'] . "\n" . $result['stdout']),
            ));
        }

        $portResult = ProcessRunner::run(['docker', 'port', $name, '1883/tcp'], null, null, 30.0);
        if ($portResult['exit_code'] !== 0 || preg_match('/(?:^|\s)(?:127\.0\.0\.1|0\.0\.0\.0|\[::\]):(\d+)/', trim($portResult['stdout']), $matches) !== 1) {
            $this->stop($name);
            throw new \RuntimeException(sprintf(
                "Could not determine the mapped broker port for %s:\n%s",
                $name,
                trim($portResult['stderr'] . "\n" . $portResult['stdout']),
            ));
        }
        $port = (int) $matches[1];

        // Wait until the broker accepts TCP connections.
        $ready = false;
        for ($i = 0; $i < 100; $i++) {
            $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
            if (is_resource($socket)) {
                fclose($socket);
                $ready = true;
                break;
            }
            usleep(100_000);
        }

        if (!$ready) {
            $logs = ProcessRunner::run(['docker', 'logs', $name], null, null, 30.0);
            $this->stop($name);
            throw new \RuntimeException(sprintf(
                "Broker container %s did not become ready on port %d.\n%s",
                $name,
                $port,
                trim($logs['stderr'] . "\n" . $logs['stdout']),
            ));
        }

        $digestResult = ProcessRunner::run(['docker', 'image', 'inspect', '--format', '{{index .RepoDigests 0}}', $image], null, null, 30.0);
        $digest = $digestResult['exit_code'] === 0 ? trim($digestResult['stdout']) : null;

        return [
            'name' => $name,
            'host' => '127.0.0.1',
            'port' => $port,
            'image' => $image,
            'digest' => $digest !== '' ? $digest : null,
        ];
    }

    public function stop(string $containerName): void
    {
        ProcessRunner::run(['docker', 'stop', '-t', '1', $containerName], null, null, 30.0);
    }
}
