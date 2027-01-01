<?php

declare(strict_types=1);

namespace PhpMqtt\Benchmarks\Support;

/**
 * Minimal foreground process runner with captured output and timeout support.
 */
final class ProcessRunner
{
    /**
     * @param list<string> $command
     * @param array<string, string>|null $env
     * @return array{exit_code: int, stdout: string, stderr: string, timed_out: bool, duration_seconds: float}
     */
    public static function run(array $command, ?string $cwd = null, ?array $env = null, ?float $timeoutSeconds = null): array
    {
        $startedAt  = hrtime(true);
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = proc_open($command, $descriptors, $pipes, $cwd, $env);
        if (!is_resource($process)) {
            return [
                'exit_code' => 127,
                'stdout' => '',
                'stderr' => 'Could not start process: ' . implode(' ', $command),
                'timed_out' => false,
                'duration_seconds' => 0.0,
            ];
        }

        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $stdout    = '';
        $stderr    = '';
        $timedOut  = false;
        $exitCode  = null;
        $deadline  = $timeoutSeconds !== null ? microtime(true) + $timeoutSeconds : null;
        $openPipes = [1 => $pipes[1], 2 => $pipes[2]];

        while (true) {
            $read   = array_values($openPipes);
            $write  = null;
            $except = null;
            $changed = $read === [] ? 0 : @stream_select($read, $write, $except, 0, 100_000);

            if ($changed !== false && $changed > 0) {
                foreach ($read as $stream) {
                    $chunk = fread($stream, 8192);
                    if ($chunk === false || $chunk === '') {
                        continue;
                    }
                    if ($stream === $pipes[1]) {
                        $stdout .= $chunk;
                    } else {
                        $stderr .= $chunk;
                    }
                }
            }

            foreach ($openPipes as $key => $stream) {
                if (feof($stream)) {
                    $remaining = stream_get_contents($stream);
                    if ($remaining !== false && $remaining !== '') {
                        if ($key === 1) {
                            $stdout .= $remaining;
                        } else {
                            $stderr .= $remaining;
                        }
                    }
                    fclose($stream);
                    unset($openPipes[$key]);
                }
            }

            $status = proc_get_status($process);
            if (!$status['running']) {
                foreach ($openPipes as $key => $stream) {
                    stream_set_blocking($stream, true);
                    $remaining = stream_get_contents($stream);
                    if ($remaining !== false && $remaining !== '') {
                        if ($key === 1) {
                            $stdout .= $remaining;
                        } else {
                            $stderr .= $remaining;
                        }
                    }
                    fclose($stream);
                    unset($openPipes[$key]);
                }

                $exitCode = $status['exitcode'];
                break;
            }

            if ($deadline !== null && microtime(true) > $deadline) {
                $timedOut = true;
                proc_terminate($process, 9);
                $exitCode = 124;
                break;
            }

            if ($openPipes === [] && !$status['running']) {
                break;
            }
        }

        if ($openPipes !== []) {
            foreach ($openPipes as $stream) {
                @fclose($stream);
            }
        }

        proc_close($process);

        return [
            'exit_code' => $exitCode ?? 1,
            'stdout' => $stdout,
            'stderr' => $stderr,
            'timed_out' => $timedOut,
            'duration_seconds' => (hrtime(true) - $startedAt) / 1e9,
        ];
    }
}
