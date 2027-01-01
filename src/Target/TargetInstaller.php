<?php

declare(strict_types=1);

namespace PhpMqtt\Benchmarks\Target;

use PhpMqtt\Benchmarks\Support\ProcessRunner;

/**
 * Resolves a php-mqtt/client tag, branch, commit or PR head and installs it into an
 * isolated Composer workspace with its own vendor/ directory.
 */
final class TargetInstaller
{
    public function __construct(
        private readonly string $repositoryUrl,
        private readonly string $workRoot,
        private readonly ?string $composerBinary = null,
    ) {
    }

    /**
     * @return array{fetch_ref: string, resolved_commit: ?string}
     */
    public function resolveRef(string $ref): array
    {
        $normalized = trim($ref);
        if ($normalized === '') {
            throw new \InvalidArgumentException('The target ref must not be empty.');
        }

        $result = ProcessRunner::run(['git', 'ls-remote', $this->repositoryUrl], null, null, 120.0);
        if ($result['exit_code'] !== 0) {
            throw new \RuntimeException(sprintf(
                "Could not list refs of %s:\n%s",
                $this->repositoryUrl,
                trim($result['stderr'] . "\n" . $result['stdout']),
            ));
        }

        $refs    = [];
        $peeled  = [];
        foreach (preg_split('/\r?\n/', trim($result['stdout'])) ?: [] as $line) {
            if (preg_match('/^([0-9a-f]{40})\s+(\S+)$/', $line, $matches) !== 1) {
                continue;
            }

            if (str_ends_with($matches[2], '^{}')) {
                $peeled[substr($matches[2], 0, -3)] = $matches[1];
            } else {
                $refs[$matches[2]] = $matches[1];
            }
        }

        $candidates = [];

        if (str_starts_with($normalized, 'refs/')) {
            $candidates[] = $normalized;
        }

        if (preg_match('/^(?:pr|pull)[\/#-]?(\d+)$/i', $normalized, $matches) === 1
            || preg_match('/^refs\/pull\/(\d+)\/head$/i', $normalized, $matches) === 1
            || preg_match('/^pull\/(\d+)\/head$/i', $normalized, $matches) === 1
        ) {
            $candidates[] = 'refs/pull/' . $matches[1] . '/head';
        }

        $candidates[] = $normalized;
        if (!str_starts_with($normalized, 'refs/')) {
            $candidates[] = 'refs/tags/' . $normalized;
            $candidates[] = 'refs/heads/' . $normalized;
        }

        foreach ($candidates as $candidate) {
            if (isset($refs[$candidate])) {
                return [
                    'fetch_ref' => preg_match('/^[0-9a-f]{40}$/i', $candidate) === 1 ? $candidate : $candidate,
                    'resolved_commit' => $peeled[$candidate] ?? $refs[$candidate],
                ];
            }
        }

        if (preg_match('/^[0-9a-f]{7,40}$/i', $normalized) === 1) {
            return ['fetch_ref' => $normalized, 'resolved_commit' => null];
        }

        throw new \RuntimeException(sprintf(
            'Ref [%s] was not found in %s. Use a tag, branch, commit SHA or pr/<number>.',
            $normalized,
            $this->repositoryUrl,
        ));
    }

    public function install(string $label, string $requestedRef): Target
    {
        $resolved = $this->resolveRef($requestedRef);
        $slug     = preg_replace('/[^A-Za-z0-9_.-]+/', '-', $label) ?: 'target';
        $workspaceDir = rtrim($this->workRoot, '/') . '/targets/' . $slug;
        $sourceDir    = $workspaceDir . '/source';

        if (!is_dir($sourceDir) && !mkdir($sourceDir, 0775, true) && !is_dir($sourceDir)) {
            throw new \RuntimeException('Cannot create target source directory: ' . $sourceDir);
        }

        $this->mustRun(['git', 'init', '-q'], $sourceDir, 'git init');
        $remoteSet = ProcessRunner::run(['git', 'remote', 'set-url', 'origin', $this->repositoryUrl], $sourceDir, null, 60.0);
        if ($remoteSet['exit_code'] !== 0) {
            $this->mustRun(['git', 'remote', 'add', 'origin', $this->repositoryUrl], $sourceDir, 'git remote add');
        }
        $this->mustRun(['git', 'config', 'advice.detachedHead', 'false'], $sourceDir, 'git config');

        $fetch = ProcessRunner::run(
            ['git', 'fetch', '--depth', '1', 'origin', $resolved['fetch_ref']],
            $sourceDir,
            null,
            300.0,
        );

        if ($fetch['exit_code'] !== 0) {
            // Some servers refuse fetching arbitrary SHAs with --depth; retry with a full fetch.
            $fetch = ProcessRunner::run(
                ['git', 'fetch', 'origin', $resolved['fetch_ref']],
                $sourceDir,
                null,
                300.0,
            );
        }

        if ($fetch['exit_code'] !== 0) {
            throw new \RuntimeException(sprintf(
                "Could not fetch ref [%s] from %s:\n%s",
                $resolved['fetch_ref'],
                $this->repositoryUrl,
                trim($fetch['stderr'] . "\n" . $fetch['stdout']),
            ));
        }

        $this->mustRun(['git', 'checkout', '-q', '--detach', 'FETCH_HEAD'], $sourceDir, 'git checkout');
        $commitResult = ProcessRunner::run(['git', 'rev-parse', 'HEAD'], $sourceDir);
        $commit       = trim($commitResult['stdout']);
        if ($commitResult['exit_code'] !== 0 || preg_match('/^[0-9a-f]{40}$/', $commit) !== 1) {
            throw new \RuntimeException(sprintf('Could not determine the checked out commit for target [%s].', $label));
        }

        $composerJson = [
            'name' => 'php-mqtt/benchmark-target-' . strtolower($slug),
            'description' => 'Isolated Composer workspace for benchmarking php-mqtt/client ref ' . $requestedRef,
            'type' => 'project',
            'require' => [
                'php-mqtt/client' => '99.99.99',
            ],
            'repositories' => [
                [
                    'type' => 'path',
                    'url' => './source',
                    'options' => [
                        'symlink' => false,
                        'versions' => [
                            'php-mqtt/client' => '99.99.99',
                        ],
                    ],
                ],
            ],
            'minimum-stability' => 'dev',
            'prefer-stable' => true,
            'config' => [
                'allow-plugins' => false,
                'sort-packages' => true,
            ],
        ];

        if (file_put_contents(
            $workspaceDir . '/composer.json',
            json_encode($composerJson, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n",
        ) === false) {
            throw new \RuntimeException('Could not write target composer.json in ' . $workspaceDir);
        }

        $composer = $this->composerBinary ?: (getenv('COMPOSER_BINARY') ?: 'composer');
        $env      = getenv();
        if (!is_array($env)) {
            $env = [];
        }
        $env['COMPOSER_ALLOW_SUPERUSER'] = '1';
        $env['COMPOSER_NO_INTERACTION']  = '1';

        $install = ProcessRunner::run(
            [$composer, 'install', '--no-interaction', '--no-progress', '--no-scripts', '--no-plugins', '--no-dev', '--prefer-dist'],
            $workspaceDir,
            $env,
            300.0,
        );

        if ($install['exit_code'] !== 0) {
            throw new \RuntimeException(sprintf(
                "Composer install failed for target [%s] (%s):\n%s",
                $label,
                $requestedRef,
                trim($install['stderr'] . "\n" . $install['stdout']),
            ));
        }

        $autoload = $workspaceDir . '/vendor/autoload.php';
        if (!is_file($autoload)) {
            throw new \RuntimeException(sprintf('Composer install for target [%s] did not create %s.', $label, $autoload));
        }

        return new Target(
            $label,
            $requestedRef,
            $resolved['fetch_ref'],
            $commit,
            $sourceDir,
            $workspaceDir,
            $autoload,
            [
                'resolved_commit' => $resolved['resolved_commit'],
                'composer_install_seconds' => $install['duration_seconds'],
            ],
        );
    }

    /**
     * @param list<string> $command
     */
    private function mustRun(array $command, string $cwd, string $label): void
    {
        $result = ProcessRunner::run($command, $cwd, null, 120.0);
        if ($result['exit_code'] !== 0) {
            throw new \RuntimeException(sprintf(
                "%s failed:\n%s",
                $label,
                trim($result['stderr'] . "\n" . $result['stdout']),
            ));
        }
    }
}
