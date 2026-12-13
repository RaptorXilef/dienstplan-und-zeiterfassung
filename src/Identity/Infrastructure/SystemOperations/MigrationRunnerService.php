<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\SystemOperations;

use App\Identity\Application\SystemOperations\MigrationExecutionResult;
use App\Identity\Application\SystemOperations\MigrationRunnerInterface;
use App\Identity\Application\SystemOperations\MigrationStatus;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\Exception\NoMigrationsFoundWithCriteria;
use Doctrine\Migrations\Exception\NoMigrationsToExecute;
use Doctrine\Migrations\Metadata\AvailableMigration;
use Doctrine\Migrations\Metadata\MigrationPlan;
use Doctrine\Migrations\Metadata\Storage\TableMetadataStorageConfiguration;
use Doctrine\Migrations\MigratorConfiguration;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class MigrationRunnerService implements MigrationRunnerInterface
{
    public function __construct(
        #[Autowire(service: 'doctrine.migrations.dependency_factory')]
        private DependencyFactory $dependencyFactory,
    ) {
    }

    public function getStatus(): MigrationStatus
    {
        $availableMigrations = $this->dependencyFactory->getMigrationRepository()->getMigrations();
        $availableItems = $availableMigrations->getItems();
        $availableCount = count($availableItems);

        $metadataTableName = $this->resolveMetadataTableName();
        $metadataStorageInitialized = $this->dependencyFactory
            ->getConnection()
            ->createSchemaManager()
            ->tablesExist([$metadataTableName]);

        if (!$metadataStorageInitialized) {
            $pendingVersions = array_values(array_map(
                static fn (AvailableMigration $migration): string => (string) $migration->getVersion(),
                $availableItems,
            ));

            return new MigrationStatus(
                executedCount: 0,
                pendingVersions: $pendingVersions,
                metadataStorageInitialized: false,
                availableCount: $availableCount,
            );
        }

        $executedMigrations = $this->dependencyFactory->getMetadataStorage()->getExecutedMigrations();
        $newMigrations = $this->dependencyFactory->getMigrationStatusCalculator()->getNewMigrations();

        $pendingVersions = array_values(array_map(
            static fn (AvailableMigration $migration): string => (string) $migration->getVersion(),
            $newMigrations->getItems(),
        ));

        return new MigrationStatus(
            executedCount: count($executedMigrations),
            pendingVersions: $pendingVersions,
            metadataStorageInitialized: true,
            availableCount: $availableCount,
        );
    }

    public function migrateToLatest(): MigrationExecutionResult
    {
        $this->dependencyFactory->getMetadataStorage()->ensureInitialized();

        $availableMigrations = $this->dependencyFactory->getMigrationRepository()->getMigrations();
        if (count($availableMigrations) === 0) {
            return new MigrationExecutionResult(
                executedVersions: [],
                executedCount: 0,
                alreadyUpToDate: true,
            );
        }

        try {
            $targetVersion = $this->dependencyFactory->getVersionAliasResolver()->resolveVersionAlias('latest');
        } catch (NoMigrationsToExecute|NoMigrationsFoundWithCriteria) {
            return new MigrationExecutionResult(
                executedVersions: [],
                executedCount: 0,
                alreadyUpToDate: true,
            );
        }

        $plan = $this->dependencyFactory->getMigrationPlanCalculator()->getPlanUntilVersion($targetVersion);
        if (count($plan) === 0) {
            return new MigrationExecutionResult(
                executedVersions: [],
                executedCount: 0,
                alreadyUpToDate: true,
            );
        }

        $plannedVersions = array_values(array_map(
            static fn (MigrationPlan $item): string => (string) $item->getVersion(),
            $plan->getItems(),
        ));

        $migratorConfiguration = (new MigratorConfiguration())
            ->setDryRun(false)
            ->setAllOrNothing(false);

        $this->dependencyFactory->getMigrator()->migrate($plan, $migratorConfiguration);

        return new MigrationExecutionResult(
            executedVersions: $plannedVersions,
            executedCount: count($plannedVersions),
            alreadyUpToDate: false,
        );
    }

    private function resolveMetadataTableName(): string
    {
        $storageConfig = $this->dependencyFactory->getConfiguration()->getMetadataStorageConfiguration();
        if ($storageConfig instanceof TableMetadataStorageConfiguration) {
            return $storageConfig->getTableName();
        }

        return 'doctrine_migration_versions';
    }
}
