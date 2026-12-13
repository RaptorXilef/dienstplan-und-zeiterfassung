<?php

declare(strict_types=1);

namespace App\Identity\Application\SystemOperations;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\Identity\Application\Audit\SecurityAuditLogger;
use App\Identity\Domain\SecurityAuditAction;

final readonly class RunPendingMigrationsHandler
{
    public function __construct(
        private MigrationRunnerInterface $migrationRunner,
        private SecurityAuditLogger $auditLogger,
    ) {
    }

    public function handle(?AuthenticatedActorInterface $actor, bool $recordAudit = true): MigrationExecutionResult
    {
        $result = $this->migrationRunner->migrateToLatest();

        if ($recordAudit) {
            $this->auditLogger->record(
                actor: $actor,
                action: SecurityAuditAction::SystemMigrationsExecutedViaBrowser,
                targetType: 'system',
                targetId: null,
                metadata: [
                    'executed_count' => $result->executedCount,
                    'executed_versions' => $result->executedVersions,
                    'already_up_to_date' => $result->alreadyUpToDate,
                    'source' => 'browser',
                ],
            );
        }

        return $result;
    }
}
