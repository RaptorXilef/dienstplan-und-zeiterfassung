<?php

declare(strict_types=1);

namespace App\Identity\Application\SystemOperations;

final readonly class DeployMaintenanceCommand
{
    public function __construct(
        public DeployMaintenanceMode $mode,
        public DeployMaintenanceSource $source,
        public bool $skipCacheClear = false,
        public string $clientIp = 'unknown',
    ) {
    }
}
