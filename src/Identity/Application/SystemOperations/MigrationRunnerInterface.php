<?php

declare(strict_types=1);

namespace App\Identity\Application\SystemOperations;

interface MigrationRunnerInterface
{
    public function getStatus(): MigrationStatus;

    public function migrateToLatest(): MigrationExecutionResult;
}
