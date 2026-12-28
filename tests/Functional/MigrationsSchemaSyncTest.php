<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\Facility\Infrastructure\Persistence\Entity\FacilityEntity;
use App\Identity\Application\SystemOperations\MigrationRunnerInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\Tests\Support\TestDatabaseCleaner;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\Index\IndexType;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\ORM\Tools\SchemaValidator;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class MigrationsSchemaSyncTest extends WebTestCase
{
    public function testFreshMigrationsMatchDoctrineOrmMetadataAndSupportStaffPersistence(): void
    {
        static::createClient();

        /** @var EntityManagerInterface $entityManager */
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $connection = $entityManager->getConnection();
        $schemaManager = $connection->createSchemaManager();

        // Start from a completely empty test database (no SchemaTool::createSchema!)
        TestDatabaseCleaner::dropAllTables($connection);

        /** @var MigrationRunnerInterface $migrationRunner */
        $migrationRunner = static::getContainer()->get(MigrationRunnerInterface::class);
        $result = $migrationRunner->migrateToLatest();

        // MariaDB/MySQL DDL triggers implicit commits while existing transactional migrations
        // leave DBAL's internal transactionNestingLevel > 0, which causes subsequent ORM flushes
        // to fail with "SAVEPOINT DOCTRINE_N does not exist". Closing resets nesting level to 0
        // and reconnects lazily on the next query (safe for MariaDB/MySQL and file-based SQLite).
        if ($connection->getTransactionNestingLevel() > 0) {
            $connection->close();
        }

        self::assertGreaterThan(0, $result->executedCount, 'Expected migrations to execute on an empty database.');

        $statusAfter = $migrationRunner->getStatus();
        self::assertSame([], $statusAfter->pendingVersions, 'Expected zero pending migrations after migrateToLatest().');

        // 1. Validate ORM mappings
        $validator = new SchemaValidator($entityManager);
        $mappingErrors = $validator->validateMapping();
        self::assertSame(
            [],
            $mappingErrors,
            "ORM mapping validation errors:\n".json_encode($mappingErrors, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        );

        // 2. Compare migrated DB schema against ORM metadata via SchemaTool::getUpdateSchemaSql()
        //    (ignoring Doctrine Migrations' own tracking table `doctrine_migration_versions`).
        $allMetadata = $entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($entityManager);
        $updateSql = array_values(array_filter(
            $schemaTool->getUpdateSchemaSql($allMetadata),
            static fn (string $sql): bool => !str_contains($sql, 'doctrine_migration_versions'),
        ));
        self::assertSame(
            [],
            $updateSql,
            "Schema drift detected between migrations and Doctrine ORM metadata:\n".implode("\n", $updateSql),
        );

        // 3. Explicitly verify critical Milestone 10A tables, columns, and seeded facility types
        $staffColumns = self::columnsByName($connection, 'staff_members');
        self::assertArrayHasKey('staff_id', $staffColumns);
        self::assertTrue($staffColumns['staff_id']->getNotnull());
        self::assertArrayHasKey('birth_date', $staffColumns);
        self::assertFalse($staffColumns['birth_date']->getNotnull());
        self::assertArrayHasKey('extended_profile_json', $staffColumns);
        self::assertFalse($staffColumns['extended_profile_json']->getNotnull());

        $staffIndexes = self::indexesByName($connection, 'staff_members');
        self::assertArrayHasKey('uniq_staff_members_facility_year_staff', $staffIndexes);
        self::assertSame(IndexType::UNIQUE, $staffIndexes['uniq_staff_members_facility_year_staff']->getType());

        $carrierColumns = self::columnsByName($connection, 'carriers');
        self::assertArrayHasKey('short_code', $carrierColumns);
        self::assertArrayHasKey('login_domain_suffix', $carrierColumns);
        self::assertArrayHasKey('annual_summary_cutoff_month', $carrierColumns);
        self::assertArrayHasKey('annual_summary_cutoff_day', $carrierColumns);
        self::assertTrue($carrierColumns['annual_summary_cutoff_month']->getNotnull());
        self::assertTrue($carrierColumns['annual_summary_cutoff_day']->getNotnull());
        self::assertArrayHasKey('schedule_publish_email_scope', $carrierColumns);
        self::assertArrayHasKey('allow_facility_schedule_email_scope_override', $carrierColumns);
        self::assertTrue($carrierColumns['schedule_publish_email_scope']->getNotnull());
        self::assertTrue($carrierColumns['allow_facility_schedule_email_scope_override']->getNotnull());
        self::assertArrayHasKey('export_zip_password_encrypted', $carrierColumns);
        self::assertFalse($carrierColumns['export_zip_password_encrypted']->getNotnull());
        self::assertArrayHasKey('allow_system_mail_fallback', $carrierColumns);
        self::assertTrue($carrierColumns['allow_system_mail_fallback']->getNotnull());
        foreach (['default_azv_enabled', 'default_rt_enabled', 'default_bu_enabled'] as $colName) {
            self::assertArrayHasKey($colName, $carrierColumns);
            self::assertTrue($carrierColumns[$colName]->getNotnull());
        }
        foreach ([
            'term_org_singular',
            'term_org_plural',
            'term_region_singular',
            'term_region_plural',
            'term_unit_singular',
            'term_unit_plural',
        ] as $colName) {
            self::assertArrayHasKey($colName, $carrierColumns);
            self::assertFalse($carrierColumns[$colName]->getNotnull());
        }

        $facilityColumns = self::columnsByName($connection, 'facility');
        self::assertArrayNotHasKey('storage_mode', $facilityColumns);
        self::assertArrayHasKey('kiosk_idle_timeout_seconds_override', $facilityColumns);
        self::assertFalse($facilityColumns['kiosk_idle_timeout_seconds_override']->getNotnull());
        self::assertArrayHasKey('export_zip_password_encrypted', $facilityColumns);
        self::assertFalse($facilityColumns['export_zip_password_encrypted']->getNotnull());
        self::assertArrayHasKey('allow_system_mail_fallback', $facilityColumns);
        self::assertTrue($facilityColumns['allow_system_mail_fallback']->getNotnull());
        self::assertArrayHasKey('custom_staff_catalogs_json', $facilityColumns);
        self::assertArrayHasKey('shift_time_templates_json', $facilityColumns);
        self::assertFalse($facilityColumns['shift_time_templates_json']->getNotnull());
        self::assertArrayHasKey('rule_templates_json', $facilityColumns);
        self::assertFalse($facilityColumns['rule_templates_json']->getNotnull());
        self::assertArrayHasKey('annual_summary_cutoff_month', $facilityColumns);
        self::assertArrayHasKey('annual_summary_cutoff_day', $facilityColumns);
        self::assertFalse($facilityColumns['annual_summary_cutoff_month']->getNotnull());
        self::assertFalse($facilityColumns['annual_summary_cutoff_day']->getNotnull());
        self::assertArrayHasKey('schedule_publish_email_scope_override', $facilityColumns);
        self::assertFalse($facilityColumns['schedule_publish_email_scope_override']->getNotnull());
        foreach (['azv_enabled_override', 'rt_enabled_override', 'bu_enabled_override'] as $colName) {
            self::assertArrayHasKey($colName, $facilityColumns);
            self::assertFalse($facilityColumns[$colName]->getNotnull());
        }
        self::assertArrayHasKey('employees_can_view_live_presence', $facilityColumns);
        self::assertTrue($facilityColumns['employees_can_view_live_presence']->getNotnull());

        $weekColumns = self::columnsByName($connection, 'week_schedules');
        self::assertArrayHasKey('published_at', $weekColumns);
        self::assertArrayHasKey('published_by_user_id', $weekColumns);
        self::assertArrayHasKey('published_snapshot_json', $weekColumns);
        self::assertFalse($weekColumns['published_at']->getNotnull());
        self::assertFalse($weekColumns['published_by_user_id']->getNotnull());
        self::assertFalse($weekColumns['published_snapshot_json']->getNotnull());

        $userColumns = self::columnsByName($connection, 'app_user');
        self::assertArrayHasKey('access_end_date', $userColumns);
        self::assertArrayHasKey('deactivated_at', $userColumns);
        self::assertArrayHasKey('deactivation_reason', $userColumns);
        self::assertArrayHasKey('scheduled_deletion_at', $userColumns);
        self::assertArrayHasKey('anonymized_at', $userColumns);
        self::assertFalse($userColumns['access_end_date']->getNotnull());
        self::assertFalse($userColumns['deactivated_at']->getNotnull());
        self::assertFalse($userColumns['deactivation_reason']->getNotnull());
        self::assertFalse($userColumns['scheduled_deletion_at']->getNotnull());
        self::assertFalse($userColumns['anonymized_at']->getNotnull());
        self::assertArrayHasKey('preferred_work_location', $userColumns);
        self::assertFalse($userColumns['preferred_work_location']->getNotnull());
        self::assertArrayHasKey('kiosk_allow_remote_toggle', $userColumns);
        self::assertTrue($userColumns['kiosk_allow_remote_toggle']->getNotnull());
        self::assertArrayHasKey('idle_timeout_seconds', $userColumns);
        self::assertFalse($userColumns['idle_timeout_seconds']->getNotnull());
        self::assertArrayHasKey('idle_warning_seconds', $userColumns);
        self::assertFalse($userColumns['idle_warning_seconds']->getNotnull());
        self::assertArrayHasKey('theme_preference', $userColumns);
        self::assertTrue($userColumns['theme_preference']->getNotnull());
        self::assertArrayHasKey('pending_email', $userColumns);
        self::assertFalse($userColumns['pending_email']->getNotnull());
        self::assertArrayHasKey('pending_email_token_hash', $userColumns);
        self::assertFalse($userColumns['pending_email_token_hash']->getNotnull());
        self::assertArrayHasKey('pending_email_expires_at', $userColumns);
        self::assertFalse($userColumns['pending_email_expires_at']->getNotnull());
        self::assertArrayHasKey('receive_admin_facility_notifications', $userColumns);
        self::assertTrue($userColumns['receive_admin_facility_notifications']->getNotnull());

        $userIndexes = self::indexesByName($connection, 'app_user');
        self::assertArrayHasKey('idx_app_user_pending_email_token', $userIndexes);

        $mailConfigColumns = self::columnsByName($connection, 'mail_configurations');
        foreach ([
            'rate_limit_per_run',
            'rate_limit_per_hour',
            'rate_limit_per_day',
            'custom_cron_enabled',
        ] as $colName) {
            self::assertArrayHasKey($colName, $mailConfigColumns);
            self::assertTrue($mailConfigColumns[$colName]->getNotnull());
        }
        self::assertArrayHasKey('custom_cron_secret_encrypted', $mailConfigColumns);
        self::assertFalse($mailConfigColumns['custom_cron_secret_encrypted']->getNotnull());
        self::assertArrayHasKey('custom_cron_last_run_at', $mailConfigColumns);
        self::assertFalse($mailConfigColumns['custom_cron_last_run_at']->getNotnull());
        $mailConfigIndexes = self::indexesByName($connection, 'mail_configurations');
        self::assertArrayHasKey('idx_mail_config_custom_cron', $mailConfigIndexes);

        self::assertTrue($schemaManager->tablesExist(['mail_outbox']));
        $mailOutboxColumns = self::columnsByName($connection, 'mail_outbox');
        foreach ([
            'id',
            'mail_config_id',
            'scope_type',
            'scope_target_id',
            'recipient_email',
            'recipient_name',
            'reply_to_email',
            'subject',
            'body_text',
            'body_html',
            'priority',
            'status',
            'attempts',
            'max_attempts',
            'next_attempt_at',
            'locked_at',
            'sent_at',
            'last_error',
            'created_at',
        ] as $colName) {
            self::assertArrayHasKey($colName, $mailOutboxColumns);
        }
        $mailOutboxIndexes = self::indexesByName($connection, 'mail_outbox');
        self::assertArrayHasKey('idx_mail_outbox_poll', $mailOutboxIndexes);
        self::assertArrayHasKey('idx_mail_outbox_rate_limit', $mailOutboxIndexes);
        self::assertArrayHasKey('idx_mail_outbox_stale_lock', $mailOutboxIndexes);
        self::assertArrayHasKey('idx_mail_outbox_cleanup', $mailOutboxIndexes);

        $securitySettingsColumns = self::columnsByName($connection, 'system_security_settings');
        foreach ([
            'idle_timeout_min_seconds',
            'idle_timeout_max_seconds',
            'idle_timeout_default_seconds',
            'kiosk_idle_timeout_default_seconds',
            'idle_warning_default_seconds',
        ] as $colName) {
            self::assertArrayHasKey($colName, $securitySettingsColumns);
            self::assertTrue($securitySettingsColumns[$colName]->getNotnull());
        }

        self::assertTrue($schemaManager->tablesExist(['remote_work_requests']));
        $remoteWorkColumns = self::columnsByName($connection, 'remote_work_requests');
        foreach ([
            'id',
            'facility_id',
            'staff_id',
            'requested_by_user_id',
            'status',
            'reason',
            'decided_by_user_id',
            'decided_by_display_name',
            'decision_reason',
            'decided_at',
            'created_at',
        ] as $colName) {
            self::assertArrayHasKey($colName, $remoteWorkColumns);
        }
        $remoteWorkIndexes = self::indexesByName($connection, 'remote_work_requests');
        self::assertArrayHasKey('idx_remote_work_req_facility_status', $remoteWorkIndexes);
        self::assertArrayHasKey('idx_remote_work_req_facility_staff', $remoteWorkIndexes);

        self::assertTrue($schemaManager->tablesExist(['overtime_credits']));
        $creditColumns = self::columnsByName($connection, 'overtime_credits');
        foreach ([
            'id',
            'facility_id',
            'staff_id',
            'credit_date',
            'minutes',
            'reason_preset',
            'reason',
            'granted_by_user_id',
            'granted_by_name',
            'granted_at',
            'revoked_at',
            'revoked_by_user_id',
            'revoked_by_name',
            'revocation_reason',
        ] as $colName) {
            self::assertArrayHasKey($colName, $creditColumns);
        }
        $creditIndexes = self::indexesByName($connection, 'overtime_credits');
        self::assertArrayHasKey('idx_overtime_credits_facility_date', $creditIndexes);
        self::assertArrayHasKey('idx_overtime_credits_facility_staff_date', $creditIndexes);

        self::assertTrue($schemaManager->tablesExist(['schedule_code_templates']));
        $codeColumns = self::columnsByName($connection, 'schedule_code_templates');
        foreach ([
            'id',
            'carrier_id',
            'facility_id',
            'code',
            'normalized_code',
            'aliases_json',
            'full_name',
            'effect',
            'counter',
            'counter_delta',
            'absence_fraction',
            'is_sensitive',
            'text_color_hex',
            'badge_background_hex',
            'sort_order',
            'is_active',
            'requestable_on_absence_hub',
            'show_in_annual_summary',
            'created_at',
            'updated_at',
        ] as $colName) {
            self::assertArrayHasKey($colName, $codeColumns);
        }
        self::assertTrue($codeColumns['requestable_on_absence_hub']->getNotnull());
        self::assertTrue($codeColumns['show_in_annual_summary']->getNotnull());

        $absenceRequestColumns = self::columnsByName($connection, 'absence_requests');
        self::assertArrayHasKey('custom_code', $absenceRequestColumns);
        self::assertFalse($absenceRequestColumns['custom_code']->getNotnull());
        self::assertArrayHasKey('custom_code_label', $absenceRequestColumns);
        self::assertFalse($absenceRequestColumns['custom_code_label']->getNotnull());

        $timeCorrectionColumns = self::columnsByName($connection, 'time_correction_requests');
        self::assertArrayHasKey('proposed_ends_next_day', $timeCorrectionColumns);
        self::assertTrue($timeCorrectionColumns['proposed_ends_next_day']->getNotnull());

        $notificationColumns = self::columnsByName($connection, 'user_notifications');
        self::assertArrayHasKey('reference_type', $notificationColumns);
        self::assertFalse($notificationColumns['reference_type']->getNotnull());
        self::assertArrayHasKey('reference_id', $notificationColumns);
        self::assertFalse($notificationColumns['reference_id']->getNotnull());
        $notificationIndexes = self::indexesByName($connection, 'user_notifications');
        self::assertArrayHasKey('idx_user_notifications_ref', $notificationIndexes);

        self::assertTrue($schemaManager->tablesExist(['support_tickets', 'support_tags', 'support_ticket_tags']));
        $supportTicketColumns = self::columnsByName($connection, 'support_tickets');
        foreach ([
            'id',
            'ticket_number',
            'category',
            'urgency',
            'urgency_rank',
            'status',
            'subject',
            'description',
            'reporter_user_id',
            'reporter_name_snapshot',
            'reporter_role_snapshot',
            'context_carrier_id',
            'context_facility_id',
            'context_facility_name',
            'context_route',
            'assigned_admin_user_id',
            'in_progress_by_user_id',
            'internal_note',
            'reporter_reply',
            'resolved_by_user_id',
            'resolved_at',
            'created_at',
            'updated_at',
        ] as $colName) {
            self::assertArrayHasKey($colName, $supportTicketColumns);
        }
        $supportTicketIndexes = self::indexesByName($connection, 'support_tickets');
        self::assertArrayHasKey('uniq_support_tickets_number', $supportTicketIndexes);
        self::assertSame(IndexType::UNIQUE, $supportTicketIndexes['uniq_support_tickets_number']->getType());
        self::assertArrayHasKey('idx_support_tickets_status_urgency_created', $supportTicketIndexes);
        self::assertArrayHasKey('idx_support_tickets_assigned_status_urgency', $supportTicketIndexes);
        self::assertArrayHasKey('idx_support_tickets_reporter_created', $supportTicketIndexes);

        $supportTagIndexes = self::indexesByName($connection, 'support_tags');
        self::assertArrayHasKey('uniq_support_tags_slug', $supportTagIndexes);
        self::assertSame(IndexType::UNIQUE, $supportTagIndexes['uniq_support_tags_slug']->getType());

        $supportTicketTagIndexes = self::indexesByName($connection, 'support_ticket_tags');
        self::assertArrayHasKey('idx_support_ticket_tags_tag', $supportTicketTagIndexes);
        $codeIndexes = self::indexesByName($connection, 'schedule_code_templates');
        self::assertArrayHasKey('uniq_schedule_code_carrier_norm', $codeIndexes);
        self::assertSame(IndexType::UNIQUE, $codeIndexes['uniq_schedule_code_carrier_norm']->getType());
        self::assertArrayHasKey('uniq_schedule_code_facility_norm', $codeIndexes);
        self::assertSame(IndexType::UNIQUE, $codeIndexes['uniq_schedule_code_facility_norm']->getType());

        self::assertTrue($schemaManager->tablesExist(['facility_types']));
        /** @var list<array{code: string, name: string, is_default: int|string}> $seededTypes */
        $seededTypes = $connection->fetchAllAssociative('SELECT code, name, is_default FROM facility_types ORDER BY sort_order ASC');
        self::assertCount(3, $seededTypes);
        self::assertSame('kita', $seededTypes[0]['code']);
        self::assertSame('Kindertagesstaette', $seededTypes[0]['name']);
        self::assertSame(1, (int) $seededTypes[0]['is_default']);
        self::assertSame('hort', $seededTypes[1]['code']);
        self::assertSame('schule', $seededTypes[2]['code']);

        self::assertTrue($schemaManager->tablesExist(['terminology_presets', 'terminology_terms']));
        $presetIndexes = self::indexesByName($connection, 'terminology_presets');
        self::assertArrayHasKey('uniq_terminology_presets_code', $presetIndexes);
        self::assertSame(IndexType::UNIQUE, $presetIndexes['uniq_terminology_presets_code']->getType());
        self::assertArrayHasKey('idx_terminology_presets_sort', $presetIndexes);

        /** @var list<array{code: string, label: string, is_system_default: int|string}> $seededPresets */
        $seededPresets = $connection->fetchAllAssociative('SELECT code, label, is_system_default FROM terminology_presets ORDER BY sort_order ASC');
        self::assertCount(3, $seededPresets);
        self::assertSame('kita_soziales', $seededPresets[0]['code']);
        self::assertSame(1, (int) $seededPresets[0]['is_system_default']);
        self::assertSame('unternehmen', $seededPresets[1]['code']);
        self::assertSame('handel_handwerk', $seededPresets[2]['code']);

        $termIndexes = self::indexesByName($connection, 'terminology_terms');
        self::assertArrayHasKey('uniq_terminology_terms_level_singular', $termIndexes);
        self::assertSame(IndexType::UNIQUE, $termIndexes['uniq_terminology_terms_level_singular']->getType());
        self::assertArrayHasKey('idx_terminology_terms_level_sort', $termIndexes);

        /** @var list<array{level: int|string, singular: string, is_protected: int|string}> $seededTerms */
        $seededTerms = $connection->fetchAllAssociative('SELECT level, singular, is_protected FROM terminology_terms ORDER BY level ASC, sort_order ASC');
        self::assertCount(19, $seededTerms);
        $protectedCount = count(array_filter($seededTerms, static fn (array $row): bool => (int) $row['is_protected'] === 1));
        self::assertSame(3, $protectedCount);

        // 4. Exercise real ORM + DatabaseWorkspaceAdapter persistence against migrated staff_members table
        $facilityId = FacilityId::fromString('019b1000-0000-7000-8000-000000000099');
        $facility = new FacilityEntity(
            id: $facilityId,
            name: 'Kita Migration Sync',
            type: 'kita',
            planningYear: 2026,
        );
        $entityManager->persist($facility);
        $entityManager->flush();

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepository */
        $workspaceRepository = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $staffId = StaffId::fromString('019b1000-0000-7000-8000-0000000000aa');

        $snapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: 'Kita Migration Sync',
            facilityType: 'kita',
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            staffMembers: [
                new StaffMemberRecord(
                    id: $staffId,
                    displayName: 'Testkraft Migration',
                    personnelNumber: 'M-100',
                    areaId: null,
                    isMinor: false,
                    weeklyWorkDays: 5,
                    weeklyHours: 39.0,
                    annualLeaveDays: 30.0,
                    carryoverLeaveDays: 0.0,
                    overtimeCarryoverMinutes: 0,
                    azvDays: 0.0,
                    regenerationDays: 0.0,
                    sortOrder: 0,
                    isActive: true,
                ),
            ],
        );

        $workspaceRepository->save($snapshot);
        $entityManager->clear();

        $reloaded = $workspaceRepository->load($facilityId, 2026);
        self::assertNotNull($reloaded);
        self::assertCount(1, $reloaded->staffMembers);
        self::assertSame($staffId->toString(), $reloaded->staffMembers[0]->id->toString());
        self::assertSame('Testkraft Migration', $reloaded->staffMembers[0]->displayName);
    }

    /**
     * @param non-empty-string $tableName
     *
     * @return array<string, Column>
     */
    private static function columnsByName(Connection $connection, string $tableName): array
    {
        $columns = [];
        foreach ($connection->createSchemaManager()->introspectTableColumnsByUnquotedName($tableName) as $column) {
            $columns[strtolower($column->getObjectName()->getIdentifier()->getValue())] = $column;
        }

        return $columns;
    }

    /**
     * @param non-empty-string $tableName
     *
     * @return array<string, Index>
     */
    private static function indexesByName(Connection $connection, string $tableName): array
    {
        $indexes = [];
        foreach ($connection->createSchemaManager()->introspectTableIndexesByUnquotedName($tableName) as $index) {
            $indexes[strtolower($index->getObjectName()->getIdentifier()->getValue())] = $index;
        }

        return $indexes;
    }
}
