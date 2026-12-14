<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261214010000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add 3-tier time tracking settings to facility and immutable physical presence, break grace, and spontaneous overtime columns to time_records.';
    }

    public function up(Schema $schema): void
    {
        if ($this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
            $this->addSql('ALTER TABLE facility ADD COLUMN punch_deviation_prompt_threshold_minutes SMALLINT NOT NULL DEFAULT 5');
            $this->addSql('ALTER TABLE facility ADD COLUMN break_grace_period_minutes SMALLINT NOT NULL DEFAULT 10');
            $this->addSql('ALTER TABLE facility ADD COLUMN alert_window_days SMALLINT NOT NULL DEFAULT 30');
            $this->addSql('ALTER TABLE facility ADD COLUMN break_warning_alert_threshold_count SMALLINT NOT NULL DEFAULT 3');
            $this->addSql('ALTER TABLE facility ADD COLUMN spontaneous_overtime_alert_threshold_minutes SMALLINT NOT NULL DEFAULT 120');

            $this->addSql('ALTER TABLE time_records ADD COLUMN physical_segments_json CLOB DEFAULT NULL');
            $this->addSql('ALTER TABLE time_records ADD COLUMN physical_breaks_json CLOB DEFAULT NULL');
            $this->addSql('ALTER TABLE time_records ADD COLUMN raw_stamped_break_minutes INTEGER NOT NULL DEFAULT 0');
            $this->addSql('ALTER TABLE time_records ADD COLUMN applied_break_grace_minutes INTEGER NOT NULL DEFAULT 0');
            $this->addSql('ALTER TABLE time_records ADD COLUMN planned_shift_summary VARCHAR(64) DEFAULT NULL');
            $this->addSql('ALTER TABLE time_records ADD COLUMN billing_start_choice VARCHAR(16) DEFAULT NULL');
            $this->addSql('ALTER TABLE time_records ADD COLUMN billing_end_choice VARCHAR(16) DEFAULT NULL');
            $this->addSql('ALTER TABLE time_records ADD COLUMN spontaneous_overtime_without_break BOOLEAN NOT NULL DEFAULT 0');
            $this->addSql('ALTER TABLE time_records ADD COLUMN spontaneous_overtime_reason CLOB DEFAULT NULL');
            $this->addSql('ALTER TABLE time_records ADD COLUMN spontaneous_overtime_minutes INTEGER NOT NULL DEFAULT 0');
            $this->addSql('ALTER TABLE time_records ADD COLUMN statutory_break_warning_triggered BOOLEAN NOT NULL DEFAULT 0');

            $this->addSql('UPDATE time_records SET physical_segments_json = segments_json, physical_breaks_json = breaks_json, raw_stamped_break_minutes = stamped_break_minutes WHERE physical_segments_json IS NULL');

            return;
        }

        $this->addSql(<<<'SQL'
            ALTER TABLE facility
                ADD punch_deviation_prompt_threshold_minutes SMALLINT NOT NULL DEFAULT 5,
                ADD break_grace_period_minutes SMALLINT NOT NULL DEFAULT 10,
                ADD alert_window_days SMALLINT NOT NULL DEFAULT 30,
                ADD break_warning_alert_threshold_count SMALLINT NOT NULL DEFAULT 3,
                ADD spontaneous_overtime_alert_threshold_minutes SMALLINT NOT NULL DEFAULT 120
        SQL);

        $this->addSql(<<<'SQL'
            ALTER TABLE time_records
                ADD physical_segments_json JSON DEFAULT NULL,
                ADD physical_breaks_json JSON DEFAULT NULL,
                ADD raw_stamped_break_minutes INT NOT NULL DEFAULT 0,
                ADD applied_break_grace_minutes INT NOT NULL DEFAULT 0,
                ADD planned_shift_summary VARCHAR(64) DEFAULT NULL,
                ADD billing_start_choice VARCHAR(16) DEFAULT NULL,
                ADD billing_end_choice VARCHAR(16) DEFAULT NULL,
                ADD spontaneous_overtime_without_break TINYINT(1) NOT NULL DEFAULT 0,
                ADD spontaneous_overtime_reason LONGTEXT DEFAULT NULL,
                ADD spontaneous_overtime_minutes INT NOT NULL DEFAULT 0,
                ADD statutory_break_warning_triggered TINYINT(1) NOT NULL DEFAULT 0
        SQL);

        $this->addSql('UPDATE time_records SET physical_segments_json = segments_json, physical_breaks_json = breaks_json, raw_stamped_break_minutes = stamped_break_minutes WHERE physical_segments_json IS NULL');
    }

    public function down(Schema $schema): void
    {
        if ($this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
            $this->addSql('ALTER TABLE time_records DROP COLUMN statutory_break_warning_triggered');
            $this->addSql('ALTER TABLE time_records DROP COLUMN spontaneous_overtime_minutes');
            $this->addSql('ALTER TABLE time_records DROP COLUMN spontaneous_overtime_reason');
            $this->addSql('ALTER TABLE time_records DROP COLUMN spontaneous_overtime_without_break');
            $this->addSql('ALTER TABLE time_records DROP COLUMN billing_end_choice');
            $this->addSql('ALTER TABLE time_records DROP COLUMN billing_start_choice');
            $this->addSql('ALTER TABLE time_records DROP COLUMN planned_shift_summary');
            $this->addSql('ALTER TABLE time_records DROP COLUMN applied_break_grace_minutes');
            $this->addSql('ALTER TABLE time_records DROP COLUMN raw_stamped_break_minutes');
            $this->addSql('ALTER TABLE time_records DROP COLUMN physical_breaks_json');
            $this->addSql('ALTER TABLE time_records DROP COLUMN physical_segments_json');

            $this->addSql('ALTER TABLE facility DROP COLUMN spontaneous_overtime_alert_threshold_minutes');
            $this->addSql('ALTER TABLE facility DROP COLUMN break_warning_alert_threshold_count');
            $this->addSql('ALTER TABLE facility DROP COLUMN alert_window_days');
            $this->addSql('ALTER TABLE facility DROP COLUMN break_grace_period_minutes');
            $this->addSql('ALTER TABLE facility DROP COLUMN punch_deviation_prompt_threshold_minutes');

            return;
        }

        $this->addSql(<<<'SQL'
            ALTER TABLE time_records
                DROP physical_segments_json,
                DROP physical_breaks_json,
                DROP raw_stamped_break_minutes,
                DROP applied_break_grace_minutes,
                DROP planned_shift_summary,
                DROP billing_start_choice,
                DROP billing_end_choice,
                DROP spontaneous_overtime_without_break,
                DROP spontaneous_overtime_reason,
                DROP spontaneous_overtime_minutes,
                DROP statutory_break_warning_triggered
        SQL);

        $this->addSql(<<<'SQL'
            ALTER TABLE facility
                DROP punch_deviation_prompt_threshold_minutes,
                DROP break_grace_period_minutes,
                DROP alert_window_days,
                DROP break_warning_alert_threshold_count,
                DROP spontaneous_overtime_alert_threshold_minutes
        SQL);
    }
}
