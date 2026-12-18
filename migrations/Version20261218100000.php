<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261218100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Milestone 14A: add published_at, published_by_user_id, and published_snapshot_json to week_schedules with safe backfill for pre-existing live schedules.';
    }

    public function up(Schema $schema): void
    {
        $isSqlite = $this->connection->getDatabasePlatform() instanceof SQLitePlatform;

        if ($schema->hasTable('week_schedules')) {
            $table = $schema->getTable('week_schedules');
            if (!$table->hasColumn('published_at')) {
                $this->addSql($isSqlite
                    ? 'ALTER TABLE week_schedules ADD COLUMN published_at DATETIME DEFAULT NULL'
                    : 'ALTER TABLE week_schedules ADD published_at DATETIME DEFAULT NULL');
            }
            if (!$table->hasColumn('published_by_user_id')) {
                $this->addSql($isSqlite
                    ? 'ALTER TABLE week_schedules ADD COLUMN published_by_user_id VARCHAR(36) DEFAULT NULL'
                    : 'ALTER TABLE week_schedules ADD published_by_user_id VARCHAR(36) DEFAULT NULL');
            }
            if (!$table->hasColumn('published_snapshot_json')) {
                $this->addSql($isSqlite
                    ? 'ALTER TABLE week_schedules ADD COLUMN published_snapshot_json CLOB DEFAULT NULL'
                    : 'ALTER TABLE week_schedules ADD published_snapshot_json JSON DEFAULT NULL');
            }
        }
    }

    public function postUp(Schema $schema): void
    {
        if (!$schema->hasTable('week_schedules')) {
            return;
        }

        $nowUtc = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');

        /** @var list<array{id: string, facility_id: string, planning_year: int|string, week_number: int|string, facility_day_notices: string|null}> $existingWeeks */
        $existingWeeks = $this->connection->fetchAllAssociative(
            'SELECT id, facility_id, planning_year, week_number, facility_day_notices FROM week_schedules WHERE published_at IS NULL AND published_snapshot_json IS NULL',
        );

        foreach ($existingWeeks as $weekRow) {
            $rawNotices = [];
            if (is_string($weekRow['facility_day_notices']) && $weekRow['facility_day_notices'] !== '') {
                $decodedNotices = json_decode($weekRow['facility_day_notices'], true);
                if (is_array($decodedNotices)) {
                    foreach ($decodedNotices as $dayKey => $noticeValue) {
                        if (is_string($noticeValue) && trim($noticeValue) !== '') {
                            $rawNotices[(string) $dayKey] = trim($noticeValue);
                        }
                    }
                }
            }

            /** @var list<array{staff_id: string, weekly_work_days_override: int|string|null, extra_row_visible: int|string|bool, days_data: string|null}> $entryRows */
            $entryRows = $this->connection->fetchAllAssociative(
                'SELECT staff_id, weekly_work_days_override, extra_row_visible, days_data FROM employee_week_entries WHERE facility_id = :facilityId AND planning_year = :planningYear AND week_number = :weekNumber ORDER BY staff_id ASC',
                [
                    'facilityId' => $weekRow['facility_id'],
                    'planningYear' => (int) $weekRow['planning_year'],
                    'weekNumber' => (int) $weekRow['week_number'],
                ],
            );

            $serializedRows = [];
            foreach ($entryRows as $entryRow) {
                $decodedDays = [];
                if (is_string($entryRow['days_data']) && $entryRow['days_data'] !== '') {
                    $parsedDays = json_decode($entryRow['days_data'], true);
                    if (is_array($parsedDays)) {
                        $decodedDays = $parsedDays;
                    }
                }

                $serializedRows[] = [
                    'staff_id' => $entryRow['staff_id'],
                    'weekly_work_days_override' => $entryRow['weekly_work_days_override'] !== null ? (int) $entryRow['weekly_work_days_override'] : null,
                    'extra_row_visible' => (bool) $entryRow['extra_row_visible'],
                    'days' => $decodedDays,
                ];
            }

            if ($rawNotices === [] && $serializedRows === []) {
                continue;
            }

            $snapshotJson = json_encode([
                'facility_day_notices' => $rawNotices,
                'employee_rows' => $serializedRows,
            ], JSON_THROW_ON_ERROR);

            $this->connection->executeStatement(
                'UPDATE week_schedules SET published_at = :publishedAt, published_snapshot_json = :snapshotJson WHERE id = :id',
                [
                    'publishedAt' => $nowUtc,
                    'snapshotJson' => $snapshotJson,
                    'id' => $weekRow['id'],
                ],
            );
        }
    }

    public function down(Schema $schema): void
    {
        $isSqlite = $this->connection->getDatabasePlatform() instanceof SQLitePlatform;

        if ($schema->hasTable('week_schedules')) {
            $table = $schema->getTable('week_schedules');
            if ($table->hasColumn('published_snapshot_json')) {
                $this->addSql($isSqlite
                    ? 'ALTER TABLE week_schedules DROP COLUMN published_snapshot_json'
                    : 'ALTER TABLE week_schedules DROP published_snapshot_json');
            }
            if ($table->hasColumn('published_by_user_id')) {
                $this->addSql($isSqlite
                    ? 'ALTER TABLE week_schedules DROP COLUMN published_by_user_id'
                    : 'ALTER TABLE week_schedules DROP published_by_user_id');
            }
            if ($table->hasColumn('published_at')) {
                $this->addSql($isSqlite
                    ? 'ALTER TABLE week_schedules DROP COLUMN published_at'
                    : 'ALTER TABLE week_schedules DROP published_at');
            }
        }
    }
}
