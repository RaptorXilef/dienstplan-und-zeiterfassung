<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Phase 29E (S3-19, S3-20): Add missing composite/lookup indexes on staff_members,
 * staff_transfers, app_user, and security_audit_logs, and enforce InnoDB on legacy MySQL/MariaDB tables.
 */
final class Version20270109100000 extends AbstractMigration
{
    /**
     * @var list<array{table: string, index: string, columns: string}>
     */
    private const array INDEXES = [
        [
            'table' => 'staff_members',
            'index' => 'idx_staff_members_staff_year',
            'columns' => 'staff_id, planning_year',
        ],
        [
            'table' => 'staff_transfers',
            'index' => 'idx_staff_transfers_target_staff',
            'columns' => 'target_staff_id',
        ],
        [
            'table' => 'app_user',
            'index' => 'idx_app_user_facility_linked_staff',
            'columns' => 'facility_id, linked_staff_id',
        ],
        [
            'table' => 'security_audit_logs',
            'index' => 'idx_audit_log_target',
            'columns' => 'target_type, target_id',
        ],
        [
            'table' => 'security_audit_logs',
            'index' => 'idx_audit_log_actor_occurred',
            'columns' => 'actor_user_id, occurred_at',
        ],
    ];

    public function getDescription(): string
    {
        return 'Phase 29E (S3-19, S3-20): Add missing DB indexes and enforce InnoDB storage engine on MariaDB/MySQL tables.';
    }

    public function up(Schema $schema): void
    {
        foreach (self::INDEXES as $definition) {
            if (!$schema->hasTable($definition['table'])) {
                continue;
            }

            if ($schema->getTable($definition['table'])->hasIndex($definition['index'])) {
                continue;
            }

            $this->addSql(sprintf(
                'CREATE INDEX %s ON %s (%s)',
                $definition['index'],
                $definition['table'],
                $definition['columns'],
            ));
        }

        if (!$this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
            $nonInnoDbTables = $this->connection->fetchFirstColumn(
                "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' AND ENGINE IS NOT NULL AND ENGINE <> 'InnoDB'",
            );

            foreach ($nonInnoDbTables as $tableName) {
                if (!is_string($tableName) || $tableName === 'doctrine_migration_versions' || preg_match('/^[a-zA-Z0-9_]+$/', $tableName) !== 1) {
                    continue;
                }

                $this->addSql(sprintf(
                    'ALTER TABLE %s ENGINE = InnoDB',
                    $this->connection->quoteSingleIdentifier($tableName),
                ));
            }
        }
    }

    public function down(Schema $schema): void
    {
        $isSqlite = $this->connection->getDatabasePlatform() instanceof SQLitePlatform;

        foreach (array_reverse(self::INDEXES) as $definition) {
            if (!$schema->hasTable($definition['table'])) {
                continue;
            }

            if (!$schema->getTable($definition['table'])->hasIndex($definition['index'])) {
                continue;
            }

            if ($isSqlite) {
                $this->addSql(sprintf('DROP INDEX %s', $definition['index']));
            } else {
                $this->addSql(sprintf('DROP INDEX %s ON %s', $definition['index'], $definition['table']));
            }
        }
    }
}
