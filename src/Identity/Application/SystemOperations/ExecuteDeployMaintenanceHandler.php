<?php

declare(strict_types=1);

namespace App\Identity\Application\SystemOperations;

use App\Identity\Application\Audit\SecurityAuditLogger;
use App\Identity\Domain\SecurityAuditAction;
use App\SharedKernel\Domain\ClockInterface;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class ExecuteDeployMaintenanceHandler
{
    public function __construct(
        private MigrationRunnerInterface $migrationRunner,
        private ApplicationCacheClearerInterface $cacheClearer,
        private SecurityAuditLogger $auditLogger,
        private Connection $connection,
        private ClockInterface $clock,
        #[Autowire(param: 'kernel.environment')]
        private string $appEnv,
    ) {
    }

    public function handle(DeployMaintenanceCommand $command): DeployMaintenanceResult
    {
        return match ($command->mode) {
            DeployMaintenanceMode::StatusPreview => $this->handleStatusPreview(),
            DeployMaintenanceMode::MigrateAndClearCache => $this->handleMigrateAndClearCache($command),
            DeployMaintenanceMode::ClearCacheOnly => $this->handleClearCacheOnly($command),
        };
    }

    public function recordRejectedToken(DeployMaintenanceSource $source, string $clientIp): bool
    {
        return $this->tryRecordAudit(
            action: SecurityAuditAction::DeployTokenRejected,
            targetType: 'deploy_endpoint',
            metadata: [
                'source' => $source->value,
                'client_ip' => $clientIp,
            ],
        );
    }

    private function handleStatusPreview(): DeployMaintenanceResult
    {
        $timestamp = $this->clock->now();

        try {
            $status = $this->migrationRunner->getStatus();

            return new DeployMaintenanceResult(
                mode: DeployMaintenanceMode::StatusPreview,
                databaseReachable: true,
                executedMigrationsTotal: $status->executedCount,
                executedMigrations: [],
                executedCount: 0,
                pendingVersionsAfter: $status->pendingVersions,
                pendingCountAfter: count($status->pendingVersions),
                cacheCleared: false,
                cacheClearResult: null,
                auditRecorded: false,
                phpVersion: PHP_VERSION,
                appEnv: $this->appEnv,
                timestamp: $timestamp,
            );
        } catch (\Throwable) {
            return new DeployMaintenanceResult(
                mode: DeployMaintenanceMode::StatusPreview,
                databaseReachable: false,
                executedMigrationsTotal: 0,
                executedMigrations: [],
                executedCount: 0,
                pendingVersionsAfter: [],
                pendingCountAfter: 0,
                cacheCleared: false,
                cacheClearResult: null,
                auditRecorded: false,
                phpVersion: PHP_VERSION,
                appEnv: $this->appEnv,
                timestamp: $timestamp,
                databaseError: 'Die Datenbank ist derzeit nicht erreichbar.',
            );
        }
    }

    private function handleMigrateAndClearCache(DeployMaintenanceCommand $command): DeployMaintenanceResult
    {
        $migrationResult = $this->migrationRunner->migrateToLatest();
        $statusAfter = $this->migrationRunner->getStatus();

        $cacheClearResult = null;
        $cacheCleared = false;
        if (!$command->skipCacheClear) {
            $cacheClearResult = $this->cacheClearer->clear();
            $cacheCleared = true;
        }

        $action = $command->source === DeployMaintenanceSource::Api
            ? SecurityAuditAction::DeployMigrationsExecutedViaApi
            : SecurityAuditAction::DeployMigrationsExecutedViaBrowser;

        $auditRecorded = $this->tryRecordAudit(
            action: $action,
            targetType: 'system_migrations',
            metadata: [
                'source' => $command->source->value,
                'client_ip' => $command->clientIp,
                'executed_count' => $migrationResult->executedCount,
                'executed_versions' => $migrationResult->executedVersions,
                'pending_count_after' => count($statusAfter->pendingVersions),
                'already_up_to_date' => $migrationResult->alreadyUpToDate,
                'cache_cleared' => $cacheCleared,
            ],
        );

        return new DeployMaintenanceResult(
            mode: DeployMaintenanceMode::MigrateAndClearCache,
            databaseReachable: true,
            executedMigrationsTotal: $statusAfter->executedCount,
            executedMigrations: $migrationResult->executedVersions,
            executedCount: $migrationResult->executedCount,
            pendingVersionsAfter: $statusAfter->pendingVersions,
            pendingCountAfter: count($statusAfter->pendingVersions),
            cacheCleared: $cacheCleared,
            cacheClearResult: $cacheClearResult,
            auditRecorded: $auditRecorded,
            phpVersion: PHP_VERSION,
            appEnv: $this->appEnv,
            timestamp: $this->clock->now(),
        );
    }

    private function handleClearCacheOnly(DeployMaintenanceCommand $command): DeployMaintenanceResult
    {
        $cacheClearResult = $this->cacheClearer->clear();

        $databaseReachable = true;
        $executedTotal = 0;
        $pendingVersions = [];
        $databaseError = null;

        try {
            $status = $this->migrationRunner->getStatus();
            $executedTotal = $status->executedCount;
            $pendingVersions = $status->pendingVersions;
        } catch (\Throwable) {
            $databaseReachable = false;
            $databaseError = 'Die Datenbank ist derzeit nicht erreichbar.';
        }

        $auditRecorded = $this->tryRecordAudit(
            action: SecurityAuditAction::DeployCacheClearedViaBrowser,
            targetType: 'application_cache',
            metadata: [
                'source' => $command->source->value,
                'client_ip' => $command->clientIp,
                'cleared_pools' => $cacheClearResult->clearedPools,
                'removed_files_count' => $cacheClearResult->removedFilesCount,
            ],
        );

        return new DeployMaintenanceResult(
            mode: DeployMaintenanceMode::ClearCacheOnly,
            databaseReachable: $databaseReachable,
            executedMigrationsTotal: $executedTotal,
            executedMigrations: [],
            executedCount: 0,
            pendingVersionsAfter: $pendingVersions,
            pendingCountAfter: count($pendingVersions),
            cacheCleared: true,
            cacheClearResult: $cacheClearResult,
            auditRecorded: $auditRecorded,
            phpVersion: PHP_VERSION,
            appEnv: $this->appEnv,
            timestamp: $this->clock->now(),
            databaseError: $databaseError,
        );
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private function tryRecordAudit(
        SecurityAuditAction $action,
        string $targetType,
        array $metadata,
    ): bool {
        try {
            if (!$this->connection->createSchemaManager()->tablesExist(['security_audit_logs'])) {
                return false;
            }

            $this->auditLogger->record(
                actor: null,
                action: $action,
                targetType: $targetType,
                targetId: null,
                metadata: $metadata,
            );

            return true;
        } catch (\Throwable) {
            return false;
        }
    }
}
