<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Phase 16G: Add optional time-adjustment override and original duration columns on shift_change_proposals
 * for unequal-hour shift swaps (MariaDB/MySQL + SQLite).
 */
final class Version20261222120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Phase 16G: Add optional proposed time-adjustment and original duration columns to shift_change_proposals';
    }

    public function up(Schema $schema): void
    {
        $isSqlite = $this->connection->getDatabasePlatform() instanceof SQLitePlatform;

        if ($schema->hasTable('shift_change_proposals')) {
            $table = $schema->getTable('shift_change_proposals');

            foreach ([
                'proposed_initiator_start_time',
                'proposed_initiator_end_time',
                'proposed_partner_start_time',
                'proposed_partner_end_time',
            ] as $timeCol) {
                if (!$table->hasColumn($timeCol)) {
                    $this->addSql($isSqlite
                        ? sprintf('ALTER TABLE shift_change_proposals ADD COLUMN %s VARCHAR(5) DEFAULT NULL', $timeCol)
                        : sprintf('ALTER TABLE shift_change_proposals ADD %s VARCHAR(5) DEFAULT NULL', $timeCol));
                }
            }

            if (!$table->hasColumn('time_adjustment_requested')) {
                $this->addSql($isSqlite
                    ? 'ALTER TABLE shift_change_proposals ADD COLUMN time_adjustment_requested BOOLEAN DEFAULT 0 NOT NULL'
                    : 'ALTER TABLE shift_change_proposals ADD time_adjustment_requested TINYINT(1) DEFAULT 0 NOT NULL');
            }

            foreach ([
                'initiator_original_duration_minutes',
                'partner_original_duration_minutes',
            ] as $durCol) {
                if (!$table->hasColumn($durCol)) {
                    $this->addSql($isSqlite
                        ? sprintf('ALTER TABLE shift_change_proposals ADD COLUMN %s INTEGER DEFAULT NULL', $durCol)
                        : sprintf('ALTER TABLE shift_change_proposals ADD %s INT DEFAULT NULL', $durCol));
                }
            }
        }
    }

    public function down(Schema $schema): void
    {
        $isSqlite = $this->connection->getDatabasePlatform() instanceof SQLitePlatform;
        $dropKeyword = $isSqlite ? 'DROP COLUMN' : 'DROP';

        if ($schema->hasTable('shift_change_proposals')) {
            $table = $schema->getTable('shift_change_proposals');
            foreach ([
                'partner_original_duration_minutes',
                'initiator_original_duration_minutes',
                'time_adjustment_requested',
                'proposed_partner_end_time',
                'proposed_partner_start_time',
                'proposed_initiator_end_time',
                'proposed_initiator_start_time',
            ] as $col) {
                if ($table->hasColumn($col)) {
                    $this->addSql(sprintf('ALTER TABLE shift_change_proposals %s %s', $dropKeyword, $col));
                }
            }
        }
    }
}
