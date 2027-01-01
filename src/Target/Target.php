<?php

declare(strict_types=1);

namespace PhpMqtt\Benchmarks\Target;

/**
 * Installed benchmark target: a php-mqtt/client ref in an isolated Composer workspace.
 */
final class Target
{
    /**
     * @param array<string, mixed> $extra
     */
    public function __construct(
        public readonly string $label,
        public readonly string $requestedRef,
        public readonly string $ref,
        public readonly string $commit,
        public readonly string $sourceDir,
        public readonly string $workspaceDir,
        public readonly string $vendorAutoload,
        public readonly array $extra = [],
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'label' => $this->label,
            'requested_ref' => $this->requestedRef,
            'ref' => $this->ref,
            'commit' => $this->commit,
            'source_dir' => $this->sourceDir,
            'workspace_dir' => $this->workspaceDir,
            'vendor_autoload' => $this->vendorAutoload,
        ] + $this->extra;
    }
}
