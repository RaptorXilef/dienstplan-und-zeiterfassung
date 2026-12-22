<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Phase 16F: Add Karenztag limits on carriers & facility, time_tracking_enabled_from start-date guard
 * on facility, cancellation workflow columns on absence_requests, and self-service/certificate columns
 * on sick_leave_records (with encrypted CLOB/LONGTEXT note/reason fields).
 */
final class Version20261222100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Phase 16F: Add Karenztag limits, time_tracking_enabled_from guard, absence cancellation and sick certificate columns';
    }

    public function up(Schema $schema): void
    {
        $isSqlite = $this->connection->getDatabasePlatform() instanceof SQLitePlatform;

        if ($schema->hasTable('carriers')) {
            $carriers = $schema->getTable('carriers');
            if (!$carriers->hasColumn('default_max_karenz_days_per_year')) {
                $this->addSql($isSqlite
                    ? 'ALTER TABLE carriers ADD COLUMN default_max_karenz_days_per_year SMALLINT DEFAULT 3 NOT NULL'
                    : 'ALTER TABLE carriers ADD default_max_karenz_days_per_year SMALLINT DEFAULT 3 NOT NULL');
            }
        }

        if ($schema->hasTable('facility')) {
            $facility = $schema->getTable('facility');
            if (!$facility->hasColumn('time_tracking_enabled_from')) {
                $this->addSql($isSqlite
                    ? 'ALTER TABLE facility ADD COLUMN time_tracking_enabled_from DATE DEFAULT NULL'
                    : 'ALTER TABLE facility ADD time_tracking_enabled_from DATE DEFAULT NULL');
            }
            if (!$facility->hasColumn('max_karenz_days_per_year_override')) {
                $this->addSql($isSqlite
                    ? 'ALTER TABLE facility ADD COLUMN max_karenz_days_per_year_override SMALLINT DEFAULT NULL'
                    : 'ALTER TABLE facility ADD max_karenz_days_per_year_override SMALLINT DEFAULT NULL');
            }
        }

        if ($schema->hasTable('absence_requests')) {
            $absenceRequests = $schema->getTable('absence_requests');
            if (!$absenceRequests->hasColumn('cancellation_requested_at')) {
                $this->addSql($isSqlite
                    ? 'ALTER TABLE absence_requests ADD COLUMN cancellation_requested_at DATETIME DEFAULT NULL'
                    : 'ALTER TABLE absence_requests ADD cancellation_requested_at DATETIME DEFAULT NULL');
            }
            if (!$absenceRequests->hasColumn('cancellation_reason')) {
                $this->addSql($isSqlite
                    ? 'ALTER TABLE absence_requests ADD COLUMN cancellation_reason CLOB DEFAULT NULL'
                    : 'ALTER TABLE absence_requests ADD cancellation_reason LONGTEXT DEFAULT NULL');
            }
            if (!$absenceRequests->hasColumn('cancellation_decided_by_user_id')) {
                $this->addSql($isSqlite
                    ? 'ALTER TABLE absence_requests ADD COLUMN cancellation_decided_by_user_id VARCHAR(36) DEFAULT NULL'
                    : 'ALTER TABLE absence_requests ADD cancellation_decided_by_user_id VARCHAR(36) DEFAULT NULL');
            }
            if (!$absenceRequests->hasColumn('cancellation_decided_by_display_name')) {
                $this->addSql($isSqlite
                    ? 'ALTER TABLE absence_requests ADD COLUMN cancellation_decided_by_display_name VARCHAR(160) DEFAULT NULL'
                    : 'ALTER TABLE absence_requests ADD cancellation_decided_by_display_name VARCHAR(160) DEFAULT NULL');
            }
            if (!$absenceRequests->hasColumn('cancellation_decision_reason')) {
                $this->addSql($isSqlite
                    ? 'ALTER TABLE absence_requests ADD COLUMN cancellation_decision_reason CLOB DEFAULT NULL'
                    : 'ALTER TABLE absence_requests ADD cancellation_decision_reason LONGTEXT DEFAULT NULL');
            }
            if (!$absenceRequests->hasColumn('cancellation_decided_at')) {
                $this->addSql($isSqlite
                    ? 'ALTER TABLE absence_requests ADD COLUMN cancellation_decided_at DATETIME DEFAULT NULL'
                    : 'ALTER TABLE absence_requests ADD cancellation_decided_at DATETIME DEFAULT NULL');
            }
        }

        if ($schema->hasTable('sick_leave_records')) {
            $sickLeaves = $schema->getTable('sick_leave_records');
            if (!$sickLeaves->hasColumn('source')) {
                $this->addSql($isSqlite
                    ? "ALTER TABLE sick_leave_records ADD COLUMN source VARCHAR(24) DEFAULT 'management' NOT NULL"
                    : "ALTER TABLE sick_leave_records ADD source VARCHAR(24) DEFAULT 'management' NOT NULL");
            }
            if (!$sickLeaves->hasColumn('certificate_requested_at')) {
                $this->addSql($isSqlite
                    ? 'ALTER TABLE sick_leave_records ADD COLUMN certificate_requested_at DATETIME DEFAULT NULL'
                    : 'ALTER TABLE sick_leave_records ADD certificate_requested_at DATETIME DEFAULT NULL');
            }
            if (!$sickLeaves->hasColumn('certificate_requested_by_user_id')) {
                $this->addSql($isSqlite
                    ? 'ALTER TABLE sick_leave_records ADD COLUMN certificate_requested_by_user_id VARCHAR(36) DEFAULT NULL'
                    : 'ALTER TABLE sick_leave_records ADD certificate_requested_by_user_id VARCHAR(36) DEFAULT NULL');
            }
            if (!$sickLeaves->hasColumn('certificate_requested_by_display_name')) {
                $this->addSql($isSqlite
                    ? 'ALTER TABLE sick_leave_records ADD COLUMN certificate_requested_by_display_name VARCHAR(160) DEFAULT NULL'
                    : 'ALTER TABLE sick_leave_records ADD certificate_requested_by_display_name VARCHAR(160) DEFAULT NULL');
            }
            if (!$sickLeaves->hasColumn('certificate_request_note')) {
                $this->addSql($isSqlite
                    ? 'ALTER TABLE sick_leave_records ADD COLUMN certificate_request_note CLOB DEFAULT NULL'
                    : 'ALTER TABLE sick_leave_records ADD certificate_request_note LONGTEXT DEFAULT NULL');
            }
        }
    }

    public function down(Schema $schema): void
    {
        $isSqlite = $this->connection->getDatabasePlatform() instanceof SQLitePlatform;
        $dropKeyword = $isSqlite ? 'DROP COLUMN' : 'DROP';

        if ($schema->hasTable('sick_leave_records')) {
            $sickLeaves = $schema->getTable('sick_leave_records');
            foreach (['certificate_request_note', 'certificate_requested_by_display_name', 'certificate_requested_by_user_id', 'certificate_requested_at', 'source'] as $col) {
                if ($sickLeaves->hasColumn($col)) {
                    $this->addSql(sprintf('ALTER TABLE sick_leave_records %s %s', $dropKeyword, $col));
                }
            }
        }

        if ($schema->hasTable('absence_requests')) {
            $absenceRequests = $schema->getTable('absence_requests');
            foreach (['cancellation_decided_at', 'cancellation_decision_reason', 'cancellation_decided_by_display_name', 'cancellation_decided_by_user_id', 'cancellation_reason', 'cancellation_requested_at'] as $col) {
                if ($absenceRequests->hasColumn($col)) {
                    $this->addSql(sprintf('ALTER TABLE absence_requests %s %s', $dropKeyword, $col));
                }
            }
        }

        if ($schema->hasTable('facility')) {
            $facility = $schema->getTable('facility');
            foreach (['max_karenz_days_per_year_override', 'time_tracking_enabled_from'] as $col) {
                if ($facility->hasColumn($col)) {
                    $this->addSql(sprintf('ALTER TABLE facility %s %s', $dropKeyword, $col));
                }
            }
        }

        if ($schema->hasTable('carriers')) {
            $carriers = $schema->getTable('carriers');
            if ($carriers->hasColumn('default_max_karenz_days_per_year')) {
                $this->addSql(sprintf('ALTER TABLE carriers %s default_max_karenz_days_per_year', $dropKeyword));
            }
        }
    }
}
