<?php

declare(strict_types=1);

namespace App\Identity\Application\SystemOperations;

final readonly class MigrationStatus
{
    /**
     * @param list<string> $pendingVersions
     */
    public function __construct(
        public int $executedCount,
        public array $pendingVersions,
        public bool $metadataStorageInitialized,
        public int $availableCount,
    ) {
    }

    public function hasPendingMigrations(): bool
    {
        return $this->pendingVersions !== [];
    }
}
