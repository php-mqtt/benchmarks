<?php

declare(strict_types=1);

namespace PhpMqtt\Benchmarks\Support;

/**
 * Process and environment inspection helpers for leak/soak scenarios.
 */
final class System
{
    public static function rssBytes(): ?int
    {
        $status = @file_get_contents('/proc/self/status');
        if ($status === false) {
            return null;
        }

        if (preg_match('/^VmRSS:\s+(\d+)\s+kB$/m', $status, $matches) === 1) {
            return ((int) $matches[1]) * 1024;
        }

        return null;
    }

    public static function fdCount(): ?int
    {
        if (!is_dir('/proc/self/fd')) {
            return null;
        }

        $entries = @scandir('/proc/self/fd');
        if ($entries === false) {
            return null;
        }

        // Subtract "." and "..".
        return max(0, count($entries) - 2);
    }

    public static function memoryUsage(): int
    {
        return memory_get_usage(false);
    }

    public static function memoryRealUsage(): int
    {
        return memory_get_usage(true);
    }

    public static function peakMemoryUsage(): int
    {
        return memory_get_peak_usage(true);
    }

    /**
     * Returns basic client version metadata exposed by the two supported adapters.
     *
     * @return array<string, string>
     */
    public static function phpRuntimeInfo(): array
    {
        return [
            'php_version' => PHP_VERSION,
            'php_sapi' => PHP_SAPI,
            'php_binary' => PHP_BINARY,
            'opcache_enabled_cli' => function_exists('ini_get') ? (string) ini_get('opcache.enable_cli') : '0',
            'xdebug_mode' => function_exists('ini_get') ? (string) ini_get('xdebug.mode') : '',
            'memory_limit' => (string) ini_get('memory_limit'),
            'pdo_sqlite' => extension_loaded('pdo_sqlite') ? 'yes' : 'no',
            'redis' => extension_loaded('redis') ? 'yes' : 'no',
        ];
    }
}
