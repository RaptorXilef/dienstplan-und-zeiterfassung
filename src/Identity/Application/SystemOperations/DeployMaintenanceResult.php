<?php

declare(strict_types=1);

namespace App\Identity\Application\SystemOperations;

final readonly class DeployMaintenanceResult
{
    /**
     * @param list<string> $executedMigrations
     * @param list<string> $pendingVersionsAfter
     */
    public function __construct(
        public DeployMaintenanceMode $mode,
        public bool $databaseReachable,
        public int $executedMigrationsTotal,
        public array $executedMigrations,
        public int $executedCount,
        public array $pendingVersionsAfter,
        public int $pendingCountAfter,
        public bool $cacheCleared,
        public ?CacheClearResult $cacheClearResult,
        public bool $auditRecorded,
        public string $phpVersion,
        public string $appEnv,
        public \DateTimeImmutable $timestamp,
        public ?string $databaseError = null,
    ) {
    }
}
