<?php

declare(strict_types=1);

namespace App\Identity\Application\SystemOperations;

final readonly class MigrationExecutionResult
{
    /**
     * @param list<string> $executedVersions
     */
    public function __construct(
        public array $executedVersions,
        public int $executedCount,
        public bool $alreadyUpToDate,
    ) {
    }
}
