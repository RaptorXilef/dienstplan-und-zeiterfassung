<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\AbsenceRequests\Domain\AbsenceRequestType;
use App\AbsenceRequests\Domain\SickLeaveType;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\AbsenceRequestEntity;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\SickLeaveRecordEntity;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\TimeCorrectionRequestEntity;
use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Notifications\MailOutboxPriority;
use App\Contracts\Notifications\MailScopeType;
use App\Contracts\Notifications\NotificationDispatcherInterface;
use App\Contracts\Notifications\NotificationDispatchItem;
use App\Contracts\Notifications\NotificationType;
use App\Contracts\Reporting\AnnualSummaryExportProviderInterface;
use App\Contracts\Security\SecretEncryptorInterface;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EducationStatus;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\OvertimeCreditRecord;
use App\Contracts\Workspace\OvertimeCreditRepositoryInterface;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\PublishedWeekSnapshot;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\Identity\Application\Port\SecurityAuditLogRepositoryInterface;
use App\Identity\Application\SystemOperations\RotateEncryptionKeyCommand;
use App\Identity\Application\SystemOperations\RotateEncryptionKeyHandler;
use App\Identity\Domain\Security\TotpService;
use App\Identity\Domain\SecurityAuditAction;
use App\Identity\Infrastructure\Security\OpenSslSecretCipher;
use App\Notifications\Infrastructure\Persistence\Entity\MailOutboxEntity;
use App\Notifications\Infrastructure\Persistence\Entity\NotificationEntity;
use App\SharedKernel\Domain\Minutes;
use App\SharedKernel\Domain\Security\FacilityExportMode;
use App\SharedKernel\Domain\StaffId;
use App\ShiftPlanning\Domain\ChangeProposal\ShiftChangeProposalStatus;
use App\ShiftPlanning\Domain\ChangeProposal\ShiftChangeProposalType;
use App\ShiftPlanning\Infrastructure\Persistence\Entity\ShiftChangeProposalEntity;
use App\TimeTracking\Domain\PunchSessionStatus;
use App\TimeTracking\Domain\PunchState;
use App\TimeTracking\Domain\TimeInterval;
use App\TimeTracking\Domain\TrackedWorkTimeResult;
use App\TimeTracking\Infrastructure\Persistence\Entity\TimeRecordEntity;
use App\TimeTracking\Infrastructure\Persistence\Entity\TimeRecordRevisionEntity;
use App\WorkspaceStorage\Application\Export\FacilityDataExporter;
use App\WorkspaceStorage\Application\Export\FacilityExportRequest;
use App\WorkspaceStorage\Infrastructure\Archive\WorkspaceSnapshotSerializer;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class SelectiveDatabaseFieldEncryptionWorkflowTest extends DatabaseWebTestCase
{
    public function testAllSensitiveColumnsAreV2EncryptedInRawSqlWhileCalculationsAndExportsWorkIdentically(): void
    {
        $facility = $this->createFacility('Kita Feldverschluesselung', planningYear: 2026);
        $facilityId = $facility->getId();
        $staffId = StaffId::fromString('019b14f0-0000-7000-8000-000000000001');

        $superAdmin = $this->createUser(
            email: 'enc14f-super@example.test',
            displayName: 'Superadmin 14F',
            plainPassword: 'SuperPassword123!',
            role: UserRole::SuperAdmin,
        );
        $employee = $this->createUser(
            email: 'enc14f-emp@example.test',
            displayName: 'Erika Muster',
            plainPassword: 'EmpPassword123!',
            role: UserRole::Mitarbeiter,
            facilityId: $facilityId,
            linkedStaffId: $staffId,
        );

        $now = new \DateTimeImmutable('2026-03-10 10:00:00', new \DateTimeZone('UTC'));

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $snapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: $facility->getName(),
            facilityType: $facility->getType(),
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            staffMembers: [
                new StaffMemberRecord(
                    id: $staffId,
                    displayName: 'Erika Muster',
                    personnelNumber: 'P-14F',
                    areaId: null,
                    isMinor: false,
                    weeklyWorkDays: 5,
                    weeklyHours: 40.0,
                    annualLeaveDays: 30.0,
                    carryoverLeaveDays: 0.0,
                    overtimeCarryoverMinutes: 0,
                    azvDays: 0.0,
                    regenerationDays: 0.0,
                    sortOrder: 0,
                    isActive: true,
                    birthDate: '1994-03-19',
                    educationStatus: EducationStatus::StaatlichAnerkannterErzieher,
                    educationSpecialization: 'Heilpaedagogik Geheim',
                    contractEndDate: '2027-08-31',
                ),
            ],
            weeks: [
                new WeekScheduleRecord(
                    weekNumber: 10,
                    facilityDayNotices: [1 => 'Betriebsausflug Geheim'],
                    employeeRows: [
                        new EmployeeWeekRecord(
                            staffId: $staffId,
                            days: [
                                1 => new DayEntryRecord(
                                    dayOfWeek: 1,
                                    block1: null,
                                    block2: null,
                                    dayNote: 'K',
                                    timesheetRemarkOverride: 'Sonderbemerkung Geheim',
                                    employeeTimesheetNote: 'Private Notiz X',
                                ),
                                2 => new DayEntryRecord(
                                    dayOfWeek: 2,
                                    block1: new ShiftBlockRecord(8, 0, 16, 30),
                                    block2: null,
                                    dayNote: 'Krank Vertretung Geheim',
                                ),
                            ],
                        ),
                    ],
                    publishedAt: $now,
                    publishedByUserId: $superAdmin->getIdString(),
                    publishedSnapshot: new PublishedWeekSnapshot(
                        facilityDayNotices: [1 => 'Publizierte Notiz Geheim'],
                        employeeRows: [
                            new EmployeeWeekRecord(
                                staffId: $staffId,
                                days: [
                                    1 => new DayEntryRecord(dayOfWeek: 1, block1: null, block2: null, dayNote: 'K'),
                                ],
                            ),
                        ],
                    ),
                ),
            ],
        );
        $workspaceRepo->save($snapshot);

        /** @var OvertimeCreditRepositoryInterface $creditRepo */
        $creditRepo = static::getContainer()->get(OvertimeCreditRepositoryInterface::class);
        $creditId = '019b14f0-0000-7000-8000-000000000010';
        $creditRepo->save(new OvertimeCreditRecord(
            id: $creditId,
            facilityId: $facilityId->toString(),
            staffId: $staffId->toString(),
            creditDate: '2026-03-04',
            minutes: 90,
            reasonPreset: 'sonderaufgabe',
            reason: 'Sonderarbeit geheim',
            grantedByUserId: $superAdmin->getIdString(),
            grantedByName: $superAdmin->getDisplayName(),
            grantedAt: $now,
            revokedAt: $now->modify('+1 hour'),
            revokedByUserId: $superAdmin->getIdString(),
            revokedByName: $superAdmin->getDisplayName(),
            revocationReason: 'Storno geheim',
        ));

        // AbsenceRequests slice entities
        $absenceId = '019b14f0-0000-7000-8000-000000000020';
        $absence = new AbsenceRequestEntity(
            id: $absenceId,
            facilityId: $facilityId,
            staffId: $staffId,
            requestedByUserId: $employee->getId(),
            type: AbsenceRequestType::Urlaub,
            startDate: new \DateTimeImmutable('2026-04-06'),
            endDate: new \DateTimeImmutable('2026-04-07'),
            employeeNote: 'Urlaubsnotiz Geheim',
            quotaExceededAtSubmission: true,
            quotaWarningSummary: 'Kontingent Warnung Geheim',
            createdAt: $now,
        );
        $absence->approve($superAdmin->getId(), $superAdmin->getDisplayName(), $now, 'Entscheidung Urlaub Geheim');
        $this->entityManager->persist($absence);

        $sickId = '019b14f0-0000-7000-8000-000000000021';
        $sick = new SickLeaveRecordEntity(
            id: $sickId,
            facilityId: $facilityId,
            staffId: $staffId,
            sickLeaveType: SickLeaveType::Krank,
            startDate: new \DateTimeImmutable('2026-03-02'),
            endDate: new \DateTimeImmutable('2026-03-02'),
            recordedByUserId: $superAdmin->getId(),
            note: 'AU liegt vor Geheim',
            createdAt: $now,
        );
        $this->entityManager->persist($sick);

        $correctionId = '019b14f0-0000-7000-8000-000000000022';
        $correction = new TimeCorrectionRequestEntity(
            id: $correctionId,
            facilityId: $facilityId,
            staffId: $staffId,
            requestedByUserId: $employee->getId(),
            workDate: new \DateTimeImmutable('2026-03-05'),
            proposedStartHour: 8,
            proposedStartMinute: 0,
            proposedEndHour: 16,
            proposedEndMinute: 0,
            proposedBreakMinutes: 30,
            reason: 'Ausstempeln vergessen Geheim',
            createdAt: $now,
        );
        $correction->reject($superAdmin->getId(), $superAdmin->getDisplayName(), $now, 'Ablehnung Zeitkorrektur Geheim');
        $this->entityManager->persist($correction);

        // TimeTracking slice entities
        $timeRecordId = '019b14f0-0000-7000-8000-000000000030';
        $workDate = new \DateTimeImmutable('2026-03-03');
        $timeRecord = new TimeRecordEntity($timeRecordId, $facilityId, $staffId, $workDate, $now);
        $interval = new TimeInterval(
            new \DateTimeImmutable('2026-03-03 07:45:00', new \DateTimeZone('UTC')),
            new \DateTimeImmutable('2026-03-03 16:30:00', new \DateTimeZone('UTC')),
        );
        $calc = new TrackedWorkTimeResult(
            grossMinutes: Minutes::fromInt(525),
            stampedBreakMinutes: Minutes::fromInt(30),
            statutoryBreakMinutes: Minutes::fromInt(30),
            effectiveBreakMinutes: Minutes::fromInt(30),
            statutoryBreakTopUpMinutes: Minutes::fromInt(0),
            netMinutes: Minutes::fromInt(495),
        );
        $timeRecord->applyPunchTransition(
            newState: new PunchState(PunchSessionStatus::CheckedOut, [$interval], []),
            calculation: $calc,
            now: $now,
            spontaneousOvertimeWithoutBreak: true,
            spontaneousOvertimeReason: 'Elterngespraech Ueberzeit Geheim',
            updateEarlyStartReason: true,
            earlyStartReason: 'Fruehdienst Vorbereitung Geheim',
            earlyStartMinutes: 15,
        );
        $timeRecord->applyRetroactiveEdit([$interval], [], $calc, $now);
        $timeRecord->disputeByEmployee('Einspruch Stempeluhr Geheim', $now);
        $this->entityManager->persist($timeRecord);

        $revisionId = '019b14f0-0000-7000-8000-000000000031';
        $revision = new TimeRecordRevisionEntity(
            id: $revisionId,
            timeRecordId: $timeRecordId,
            facilityId: $facilityId,
            staffId: $staffId,
            workDate: $workDate,
            editedByUserId: $superAdmin->getId(),
            editedByDisplayName: $superAdmin->getDisplayName(),
            editedAt: $now,
            reason: 'Revisionsgrund Geheim',
            previousSnapshotJson: ['status' => 'checked_out', 'netMinutes' => 480],
            newSnapshotJson: ['status' => 'checked_out', 'netMinutes' => 495],
        );
        $revision->recordEmployeeDecision(TimeRecordRevisionEntity::DECISION_DISPUTED, 'Mitarbeiter Rueckfrage Geheim', $now);
        $this->entityManager->persist($revision);

        // ShiftPlanning slice entity
        $proposalId = '019b14f0-0000-7000-8000-000000000040';
        $proposal = new ShiftChangeProposalEntity(
            id: $proposalId,
            facilityId: $facilityId,
            workDate: new \DateTimeImmutable('2026-03-06'),
            type: ShiftChangeProposalType::ShiftAdjustment,
            initialStatus: ShiftChangeProposalStatus::PendingApproval,
            initiatorStaffId: $staffId,
            initiatorUserId: $employee->getId(),
            partnerStaffId: null,
            initiatorOriginalSummary: '08:00-16:00 / KA Geheim',
            initiatorProposedBlock1: new ShiftBlockRecord(9, 0, 17, 0),
            initiatorProposedBlock2: null,
            partnerOriginalSummary: 'Krank Partner Geheim',
            partnerProposedBlock1: null,
            partnerProposedBlock2: null,
            reason: 'Tauschgrund Arzt Geheim',
            coverageWarningSummary: 'Unterdeckung Warnung Geheim',
            createdAt: $now,
        );
        $proposal->reject($superAdmin->getId(), $superAdmin->getDisplayName(), $now, 'Ablehnung Diensttausch Geheim');
        $this->entityManager->persist($proposal);

        // S1-10: MailOutboxEntity subject must also be encrypted at rest
        $outboxId = '019b14f0-0000-7000-8000-000000000050';
        $outbox = new MailOutboxEntity(
            id: $outboxId,
            mailConfigId: '019b14f0-0000-7000-8000-000000000051',
            scopeType: MailScopeType::Facility,
            scopeTargetId: $facilityId->toString(),
            recipientEmail: $employee->getEmail(),
            recipientName: $employee->getDisplayName(),
            replyToEmail: null,
            subject: 'Geheimer Mail-Betreff 29A',
            bodyText: 'Geheimer Mail-Text 29A',
            bodyHtml: '<p>Geheimer Mail-HTML 29A</p>',
            priority: MailOutboxPriority::Normal,
            now: $now,
        );
        $this->entityManager->persist($outbox);

        $this->entityManager->flush();

        // Notifications slice entity
        /** @var NotificationDispatcherInterface $dispatcher */
        $dispatcher = static::getContainer()->get(NotificationDispatcherInterface::class);
        $dispatcher->dispatch(new NotificationDispatchItem(
            recipientUserId: $employee->getId(),
            facilityId: $facilityId,
            type: NotificationType::AbsenceRequestApproved,
            title: 'Urlaub genehmigt Geheimtitel',
            body: 'Ihre Anfrage wurde bearbeitet: Geheime Benachrichtigung',
            actionUrl: '/facilities/'.$facilityId->toString().'/requests',
        ));

        $this->entityManager->clear();

        // 1. Raw SQL verification across ALL 11 tables
        $connection = $this->entityManager->getConnection();

        $weekRow = $connection->fetchAssociative('SELECT facility_id, planning_year, week_number, facility_day_notices, published_snapshot_json FROM week_schedules WHERE facility_id = ?', [$facilityId->toString()]);
        self::assertIsArray($weekRow);
        self::assertSame(2026, (int) $weekRow['planning_year']);
        self::assertSame(10, (int) $weekRow['week_number']);
        self::assertStringStartsWith('v2:', (string) $weekRow['facility_day_notices']);
        self::assertStringStartsWith('v2:', (string) $weekRow['published_snapshot_json']);
        self::assertStringNotContainsString('Betriebsausflug', (string) $weekRow['facility_day_notices']);
        self::assertStringNotContainsString('Publizierte Notiz', (string) $weekRow['published_snapshot_json']);

        $entryRow = $connection->fetchAssociative('SELECT days_data FROM employee_week_entries WHERE facility_id = ? AND staff_id = ?', [$facilityId->toString(), $staffId->toString()]);
        self::assertIsArray($entryRow);
        self::assertStringStartsWith('v2:', (string) $entryRow['days_data']);
        self::assertStringNotContainsString('Krank', (string) $entryRow['days_data']);
        self::assertStringNotContainsString('Private Notiz X', (string) $entryRow['days_data']);
        self::assertStringNotContainsString('Sonderbemerkung', (string) $entryRow['days_data']);

        $staffRow = $connection->fetchAssociative('SELECT birth_date, extended_profile_json, display_name FROM staff_members WHERE facility_id = ? AND staff_id = ?', [$facilityId->toString(), $staffId->toString()]);
        self::assertIsArray($staffRow);
        self::assertSame('Erika Muster', $staffRow['display_name']);
        self::assertStringStartsWith('v2:', (string) $staffRow['birth_date']);
        self::assertStringStartsWith('v2:', (string) $staffRow['extended_profile_json']);
        self::assertStringNotContainsString('1994-03-19', (string) $staffRow['birth_date']);
        self::assertStringNotContainsString('Heilpaedagogik', (string) $staffRow['extended_profile_json']);

        $creditRow = $connection->fetchAssociative('SELECT credit_date, reason, revocation_reason FROM overtime_credits WHERE id = ?', [$creditId]);
        self::assertIsArray($creditRow);
        self::assertSame('2026-03-04', $creditRow['credit_date']);
        self::assertStringStartsWith('v2:', (string) $creditRow['reason']);
        self::assertStringStartsWith('v2:', (string) $creditRow['revocation_reason']);
        self::assertStringNotContainsString('Sonderarbeit geheim', (string) $creditRow['reason']);
        self::assertStringNotContainsString('Storno geheim', (string) $creditRow['revocation_reason']);

        $absenceRow = $connection->fetchAssociative('SELECT employee_note, decision_reason, quota_warning_summary FROM absence_requests WHERE id = ?', [$absenceId]);
        self::assertIsArray($absenceRow);
        self::assertStringStartsWith('v2:', (string) $absenceRow['employee_note']);
        self::assertStringStartsWith('v2:', (string) $absenceRow['decision_reason']);
        self::assertStringStartsWith('v2:', (string) $absenceRow['quota_warning_summary']);
        self::assertStringNotContainsString('Urlaubsnotiz', (string) $absenceRow['employee_note']);

        $sickRow = $connection->fetchAssociative('SELECT note FROM sick_leave_records WHERE id = ?', [$sickId]);
        self::assertIsArray($sickRow);
        self::assertStringStartsWith('v2:', (string) $sickRow['note']);
        self::assertStringNotContainsString('AU liegt vor', (string) $sickRow['note']);

        $corrRow = $connection->fetchAssociative('SELECT reason, decision_reason FROM time_correction_requests WHERE id = ?', [$correctionId]);
        self::assertIsArray($corrRow);
        self::assertStringStartsWith('v2:', (string) $corrRow['reason']);
        self::assertStringStartsWith('v2:', (string) $corrRow['decision_reason']);
        self::assertStringNotContainsString('Ausstempeln', (string) $corrRow['reason']);

        $timeRow = $connection->fetchAssociative('SELECT work_date, spontaneous_overtime_reason, early_start_reason, employee_dispute_note FROM time_records WHERE id = ?', [$timeRecordId]);
        self::assertIsArray($timeRow);
        self::assertSame('2026-03-03', $timeRow['work_date']);
        self::assertStringStartsWith('v2:', (string) $timeRow['spontaneous_overtime_reason']);
        self::assertStringStartsWith('v2:', (string) $timeRow['early_start_reason']);
        self::assertStringStartsWith('v2:', (string) $timeRow['employee_dispute_note']);
        self::assertStringNotContainsString('Elterngespraech', (string) $timeRow['spontaneous_overtime_reason']);

        $revRow = $connection->fetchAssociative('SELECT reason, employee_decision_note, previous_snapshot_json, new_snapshot_json FROM time_record_revisions WHERE id = ?', [$revisionId]);
        self::assertIsArray($revRow);
        self::assertStringStartsWith('v2:', (string) $revRow['reason']);
        self::assertStringStartsWith('v2:', (string) $revRow['employee_decision_note']);
        self::assertStringStartsWith('v2:', (string) $revRow['previous_snapshot_json']);
        self::assertStringStartsWith('v2:', (string) $revRow['new_snapshot_json']);
        self::assertStringNotContainsString('Revisionsgrund', (string) $revRow['reason']);
        self::assertStringNotContainsString('checked_out', (string) $revRow['new_snapshot_json']);

        $propRow = $connection->fetchAssociative('SELECT initiator_original_summary, partner_original_summary, reason, decision_reason, coverage_warning_summary FROM shift_change_proposals WHERE id = ?', [$proposalId]);
        self::assertIsArray($propRow);
        self::assertStringStartsWith('v2:', (string) $propRow['initiator_original_summary']);
        self::assertStringStartsWith('v2:', (string) $propRow['partner_original_summary']);
        self::assertStringNotContainsString('KA Geheim', (string) $propRow['initiator_original_summary']);
        self::assertStringNotContainsString('Krank Partner Geheim', (string) $propRow['partner_original_summary']);
        self::assertStringStartsWith('v2:', (string) $propRow['reason']);
        self::assertStringStartsWith('v2:', (string) $propRow['decision_reason']);
        self::assertStringStartsWith('v2:', (string) $propRow['coverage_warning_summary']);
        self::assertStringNotContainsString('Tauschgrund', (string) $propRow['reason']);

        $outboxRow = $connection->fetchAssociative('SELECT subject, body_text, body_html FROM mail_outbox WHERE id = ?', [$outboxId]);
        self::assertIsArray($outboxRow);
        self::assertStringStartsWith('v2:', (string) $outboxRow['subject']);
        self::assertStringStartsWith('v2:', (string) $outboxRow['body_text']);
        self::assertStringStartsWith('v2:', (string) $outboxRow['body_html']);
        self::assertStringNotContainsString('Geheimer Mail-Betreff 29A', (string) $outboxRow['subject']);

        // Verify ORM hydrates plaintext for S1-10 columns
        $reloadedProposal = $this->entityManager->find(ShiftChangeProposalEntity::class, $proposalId);
        self::assertNotNull($reloadedProposal);
        self::assertSame('08:00-16:00 / KA Geheim', $reloadedProposal->getInitiatorOriginalSummary());
        self::assertSame('Krank Partner Geheim', $reloadedProposal->getPartnerOriginalSummary());
        $reloadedOutbox = $this->entityManager->find(MailOutboxEntity::class, $outboxId);
        self::assertNotNull($reloadedOutbox);
        self::assertSame('Geheimer Mail-Betreff 29A', $reloadedOutbox->toOutboundEmailMessage()->subject);

        $notifRow = $connection->fetchAssociative('SELECT type, is_read, title, body FROM user_notifications WHERE recipient_user_id = ?', [$employee->getIdString()]);
        self::assertIsArray($notifRow);
        self::assertSame(NotificationType::AbsenceRequestApproved->value, $notifRow['type']);
        self::assertSame(0, (int) $notifRow['is_read']);
        self::assertStringStartsWith('v2:', (string) $notifRow['title']);
        self::assertStringStartsWith('v2:', (string) $notifRow['body']);
        self::assertStringNotContainsString('Geheimtitel', (string) $notifRow['title']);
        self::assertStringNotContainsString('Geheime Benachrichtigung', (string) $notifRow['body']);

        // Unencrypted lookup column app_user.email stays plain
        $userRow = $connection->fetchAssociative('SELECT email FROM app_user WHERE id = ?', [$employee->getIdString()]);
        self::assertIsArray($userRow);
        self::assertSame('enc14f-emp@example.test', $userRow['email']);

        // 2. Application reload, annual summary calculation (K = 1!), and AES-256 ZIP export proof
        $reloadedSnapshot = $workspaceRepo->load($facilityId, 2026);
        self::assertNotNull($reloadedSnapshot);
        self::assertSame('1994-03-19', $reloadedSnapshot->staffMembers[0]->birthDate);
        self::assertSame('Heilpaedagogik Geheim', $reloadedSnapshot->staffMembers[0]->educationSpecialization);
        self::assertSame([1 => 'Betriebsausflug Geheim'], $reloadedSnapshot->weeks[0]->facilityDayNotices);
        self::assertSame('K', $reloadedSnapshot->weeks[0]->employeeRows[0]->days[1]->dayNote);
        self::assertSame('Private Notiz X', $reloadedSnapshot->weeks[0]->employeeRows[0]->days[1]->employeeTimesheetNote);
        self::assertSame('Sonderarbeit geheim', $reloadedSnapshot->overtimeCredits[0]->reason);
        self::assertSame('Storno geheim', $reloadedSnapshot->overtimeCredits[0]->revocationReason);

        /** @var AnnualSummaryExportProviderInterface $annualProvider */
        $annualProvider = static::getContainer()->get(AnnualSummaryExportProviderInterface::class);
        $annualSummaries = $annualProvider->buildAnnualSummaries($facilityId, [2026]);
        self::assertCount(1, $annualSummaries);
        $summaryJson = json_encode($annualSummaries, JSON_THROW_ON_ERROR);
        self::assertStringContainsString('"krank":1', $summaryJson);

        /** @var FacilityDataExporter $exporter */
        $exporter = static::getContainer()->get(FacilityDataExporter::class);
        $exportResult = $exporter->export(
            new FacilityExportRequest(
                facilityId: $facilityId,
                mode: FacilityExportMode::FullFacility,
                selectedYears: [2026],
                oneTimePassword: 'ExportTestPass14F!',
                oneTimePasswordConfirmation: 'ExportTestPass14F!',
            ),
            $superAdmin,
        );

        $tmpZip = tempnam(sys_get_temp_dir(), 'exp14f_');
        self::assertNotFalse($tmpZip);
        file_put_contents($tmpZip, $exportResult->zipBinary);

        $zip = new \ZipArchive();
        self::assertTrue($zip->open($tmpZip) === true);
        $zip->setPassword('ExportTestPass14F!');
        $staffJson = (string) $zip->getFromName('staff.json');
        $scheduleJson = (string) $zip->getFromName('schedules/2026.json');
        $creditsJson = (string) $zip->getFromName('overtime_credits.json');
        $absencesJson = (string) $zip->getFromName('absence_requests.json');
        $timeJson = (string) $zip->getFromName('time_tracking.json');
        $zip->close();
        @unlink($tmpZip);

        self::assertStringContainsString('1994-03-19', $staffJson);
        self::assertStringContainsString('Heilpaedagogik Geheim', $staffJson);
        self::assertStringNotContainsString('v2:', $staffJson);
        self::assertStringContainsString('Private Notiz X', $scheduleJson);
        self::assertStringContainsString('Betriebsausflug Geheim', $scheduleJson);
        self::assertStringNotContainsString('v2:', $scheduleJson);
        self::assertStringContainsString('Sonderarbeit geheim', $creditsJson);
        self::assertStringContainsString('Storno geheim', $creditsJson);
        self::assertStringNotContainsString('v2:', $creditsJson);
        self::assertStringContainsString('Urlaubsnotiz Geheim', $absencesJson);
        self::assertStringContainsString('AU liegt vor Geheim', $absencesJson);
        self::assertStringContainsString('Ausstempeln vergessen Geheim', $absencesJson);
        self::assertStringContainsString('Tauschgrund Arzt Geheim', $absencesJson);
        self::assertStringNotContainsString('v2:', $absencesJson);
        self::assertStringContainsString('Elterngespraech Ueberzeit Geheim', $timeJson);
        self::assertStringContainsString('Fruehdienst Vorbereitung Geheim', $timeJson);
        self::assertStringContainsString('Revisionsgrund Geheim', $timeJson);
        self::assertStringNotContainsString('v2:', $timeJson);
    }

    public function testLegacyPlaintextCompatibilityCliAndAdminSystemStepUpReEncryption(): void
    {
        $facility = $this->createFacility('Kita Legacy 14F', planningYear: 2026);
        $facilityId = $facility->getId();
        $staffId = StaffId::fromString('019b14f0-0000-7000-8000-000000000101');

        $superAdmin = $this->createUser(
            email: 'legacy14f-super@example.test',
            displayName: 'Legacy Superadmin',
            plainPassword: 'SuperPassword123!',
            role: UserRole::SuperAdmin,
        );
        $superSecret = $this->enrollTotpForUser($superAdmin);

        $employee = $this->createUser(
            email: 'legacy14f-emp@example.test',
            displayName: 'Alt Mitarbeiter',
            plainPassword: 'EmpPassword123!',
            role: UserRole::Mitarbeiter,
            facilityId: $facilityId,
            linkedStaffId: $staffId,
        );

        $now = new \DateTimeImmutable('2026-03-10 10:00:00', new \DateTimeZone('UTC'));

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $workspaceRepo->save(new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: $facility->getName(),
            facilityType: $facility->getType(),
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            staffMembers: [
                new StaffMemberRecord(
                    id: $staffId,
                    displayName: 'Alt Mitarbeiter',
                    personnelNumber: null,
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
                    birthDate: '1988-11-22',
                ),
            ],
            weeks: [
                new WeekScheduleRecord(
                    weekNumber: 11,
                    facilityDayNotices: [2 => 'Alt Notice'],
                    employeeRows: [
                        new EmployeeWeekRecord(
                            staffId: $staffId,
                            days: [
                                1 => new DayEntryRecord(dayOfWeek: 1, block1: null, block2: null, dayNote: 'K'),
                            ],
                        ),
                    ],
                ),
            ],
        ));

        /** @var OvertimeCreditRepositoryInterface $creditRepo */
        $creditRepo = static::getContainer()->get(OvertimeCreditRepositoryInterface::class);
        $creditId = '019b14f0-0000-7000-8000-000000000110';
        $creditRepo->save(new OvertimeCreditRecord(
            id: $creditId,
            facilityId: $facilityId->toString(),
            staffId: $staffId->toString(),
            creditDate: '2026-03-09',
            minutes: 60,
            reasonPreset: 'sonderaufgabe',
            reason: 'Alt Gutschrift Klartext',
            grantedByUserId: $superAdmin->getIdString(),
            grantedByName: $superAdmin->getDisplayName(),
            grantedAt: $now,
        ));

        $absenceId = '019b14f0-0000-7000-8000-000000000120';
        $this->entityManager->persist(new AbsenceRequestEntity(
            id: $absenceId,
            facilityId: $facilityId,
            staffId: $staffId,
            requestedByUserId: $employee->getId(),
            type: AbsenceRequestType::Urlaub,
            startDate: new \DateTimeImmutable('2026-05-04'),
            endDate: new \DateTimeImmutable('2026-05-05'),
            employeeNote: 'Alt Antrag Klartext',
            createdAt: $now,
        ));

        $timeRecordId = '019b14f0-0000-7000-8000-000000000130';
        $timeRecord = new TimeRecordEntity($timeRecordId, $facilityId, $staffId, new \DateTimeImmutable('2026-03-09'), $now);
        $this->entityManager->persist($timeRecord);
        $this->entityManager->flush();

        /** @var NotificationDispatcherInterface $dispatcher */
        $dispatcher = static::getContainer()->get(NotificationDispatcherInterface::class);
        $dispatcher->dispatch(new NotificationDispatchItem(
            recipientUserId: $employee->getId(),
            facilityId: $facilityId,
            type: NotificationType::SchedulePublished,
            title: 'Alt Titel Klartext',
            body: 'Alt Nachricht Klartext',
            actionUrl: null,
        ));

        // Inject raw pre-14F legacy plaintext directly via SQL
        /** @var WorkspaceSnapshotSerializer $serializer */
        $serializer = static::getContainer()->get(WorkspaceSnapshotSerializer::class);
        $legacyDaysJson = json_encode(
            $serializer->daysToArray([1 => new DayEntryRecord(dayOfWeek: 1, block1: null, block2: null, dayNote: 'K')]),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE,
        );
        $connection = $this->entityManager->getConnection();
        $connection->update('employee_week_entries', [
            'days_data' => $legacyDaysJson,
        ], ['facility_id' => $facilityId->toString(), 'staff_id' => $staffId->toString()]);
        $connection->update('staff_members', [
            'birth_date' => '1988-11-22',
        ], ['facility_id' => $facilityId->toString(), 'staff_id' => $staffId->toString()]);
        $connection->update('overtime_credits', [
            'reason' => 'Alt Gutschrift Klartext',
        ], ['id' => $creditId]);
        $connection->update('absence_requests', [
            'employee_note' => 'Alt Antrag Klartext',
        ], ['id' => $absenceId]);
        $connection->update('time_records', [
            'early_start_reason' => 'Alt Fruehstart Klartext',
        ], ['id' => $timeRecordId]);
        $connection->update('user_notifications', [
            'title' => 'Alt Titel Klartext',
            'body' => 'Alt Nachricht Klartext',
        ], ['recipient_user_id' => $employee->getIdString()]);

        $this->entityManager->clear();

        // 1. Verify transparent reading of legacy plaintext rows
        $loadedSnapshot = $workspaceRepo->load($facilityId, 2026);
        self::assertNotNull($loadedSnapshot);
        self::assertSame('1988-11-22', $loadedSnapshot->staffMembers[0]->birthDate);
        self::assertSame('K', $loadedSnapshot->weeks[0]->employeeRows[0]->days[1]->dayNote);
        self::assertSame('Alt Gutschrift Klartext', $loadedSnapshot->overtimeCredits[0]->reason);
        $loadedAbsence = $this->entityManager->find(AbsenceRequestEntity::class, $absenceId);
        self::assertNotNull($loadedAbsence);
        self::assertSame('Alt Antrag Klartext', $loadedAbsence->getEmployeeNote());
        $loadedTime = $this->entityManager->find(TimeRecordEntity::class, $timeRecordId);
        self::assertNotNull($loadedTime);
        self::assertSame('Alt Fruehstart Klartext', $loadedTime->getEarlyStartReason());

        // 2. CLI dry-run detects all 7 legacy plaintext fields without mutating DB
        self::assertNotNull(static::$kernel);
        $application = new Application(static::$kernel);
        $cliCommand = $application->find('app:security:encrypt-legacy-fields');
        $tester = new CommandTester($cliCommand);

        $dryExit = $tester->execute(['--dry-run' => true]);
        self::assertSame(Command::SUCCESS, $dryExit);
        self::assertStringContainsString('7 Alt-Felder im Klartext gefunden', $tester->getDisplay());
        self::assertSame('Alt Gutschrift Klartext', $connection->fetchOne('SELECT reason FROM overtime_credits WHERE id = ?', [$creditId]));

        // 3. /admin/system shows legacy plaintext warning and re-encrypts via Step-Up POST
        $this->loginUserWithMfa($superAdmin);
        $crawler = $this->client->request('GET', '/admin/system');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', '7 Alt-Felder im Klartext gefunden');

        $csrfToken = (string) $crawler->filter('form[action="/admin/system/encryption/encrypt-legacy"] input[name="_token"]')->attr('value');
        /** @var TotpService $totpService */
        $totpService = static::getContainer()->get(TotpService::class);
        $freshCode = $totpService->computeCode($superSecret);

        $this->client->request('POST', '/admin/system/encryption/encrypt-legacy', [
            '_token' => $csrfToken,
            'current_password' => 'SuperPassword123!',
            'totp_code' => $freshCode,
        ]);
        self::assertResponseRedirects('/admin/system');
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Alle sensiblen Datenbankfelder vollstaendig v2-verschluesselt');

        // Verify ALL 7 previously plaintext columns are now v2:-encrypted in raw SQL
        self::assertStringStartsWith('v2:', (string) $connection->fetchOne('SELECT days_data FROM employee_week_entries WHERE facility_id = ?', [$facilityId->toString()]));
        self::assertStringStartsWith('v2:', (string) $connection->fetchOne('SELECT birth_date FROM staff_members WHERE facility_id = ?', [$facilityId->toString()]));
        self::assertStringStartsWith('v2:', $connection->fetchOne('SELECT reason FROM overtime_credits WHERE id = ?', [$creditId]));
        self::assertStringStartsWith('v2:', (string) $connection->fetchOne('SELECT employee_note FROM absence_requests WHERE id = ?', [$absenceId]));
        self::assertStringStartsWith('v2:', (string) $connection->fetchOne('SELECT early_start_reason FROM time_records WHERE id = ?', [$timeRecordId]));
        self::assertStringStartsWith('v2:', (string) $connection->fetchOne('SELECT body FROM user_notifications WHERE recipient_user_id = ?', [$employee->getIdString()]));

        // Audit log entry recorded
        /** @var SecurityAuditLogRepositoryInterface $auditRepo */
        $auditRepo = static::getContainer()->get(SecurityAuditLogRepositoryInterface::class);
        $auditEntries = $auditRepo->findLatest(10, SecurityAuditAction::LegacyFieldsEncrypted->value);
        self::assertCount(1, $auditEntries);
        self::assertSame('browser', $auditEntries[0]->getMetadata()['source'] ?? null);

        // 4. Re-inject 1 legacy plaintext row and verify live CLI command encrypts it cleanly
        $connection->update('overtime_credits', ['reason' => 'CLI Legacy Klartext'], ['id' => $creditId]);
        $liveExit = $tester->execute([]);
        self::assertSame(Command::SUCCESS, $liveExit);
        self::assertStringContainsString('Nachverschluesselung erfolgreich: 1 Feld(er)', $tester->getDisplay());
        self::assertStringStartsWith('v2:', $connection->fetchOne('SELECT reason FROM overtime_credits WHERE id = ?', [$creditId]));

        $this->entityManager->clear();
        self::assertSame('CLI Legacy Klartext', $creditRepo->findById($facilityId, $creditId)?->reason);
    }

    public function testFullKeyRotationRotatesAllFiveSlicesAtomically(): void
    {
        $oldKey = 'old-14f-rotation-key-2025';
        $oldCipher = new OpenSslSecretCipher('old-app-secret', $oldKey);

        $facility = $this->createFacility('Kita Rotation 14F', planningYear: 2026);
        $facilityId = $facility->getId();
        $staffId = StaffId::fromString('019b14f0-0000-7000-8000-000000000201');
        $user = $this->createUser(
            email: 'rot14f@example.test',
            displayName: 'Rotation User',
            plainPassword: 'RotPassword123!',
            role: UserRole::Mitarbeiter,
            facilityId: $facilityId,
            linkedStaffId: $staffId,
        );
        $now = new \DateTimeImmutable('2026-03-10 10:00:00', new \DateTimeZone('UTC'));

        /** @var OvertimeCreditRepositoryInterface $creditRepo */
        $creditRepo = static::getContainer()->get(OvertimeCreditRepositoryInterface::class);
        $creditId = '019b14f0-0000-7000-8000-000000000210';
        $creditRepo->save(new OvertimeCreditRecord(
            id: $creditId,
            facilityId: $facilityId->toString(),
            staffId: $staffId->toString(),
            creditDate: '2026-03-10',
            minutes: 45,
            reasonPreset: 'sonderaufgabe',
            reason: 'Rotation Workspace',
            grantedByUserId: $user->getIdString(),
            grantedByName: $user->getDisplayName(),
            grantedAt: $now,
        ));

        $absenceId = '019b14f0-0000-7000-8000-000000000220';
        $this->entityManager->persist(new AbsenceRequestEntity(
            id: $absenceId,
            facilityId: $facilityId,
            staffId: $staffId,
            requestedByUserId: $user->getId(),
            type: AbsenceRequestType::Urlaub,
            startDate: new \DateTimeImmutable('2026-06-01'),
            endDate: new \DateTimeImmutable('2026-06-02'),
            employeeNote: 'Rotation Absence',
            createdAt: $now,
        ));

        $timeRecordId = '019b14f0-0000-7000-8000-000000000230';
        $this->entityManager->persist(new TimeRecordEntity($timeRecordId, $facilityId, $staffId, new \DateTimeImmutable('2026-03-10'), $now));

        $proposalId = '019b14f0-0000-7000-8000-000000000240';
        $this->entityManager->persist(new ShiftChangeProposalEntity(
            id: $proposalId,
            facilityId: $facilityId,
            workDate: new \DateTimeImmutable('2026-03-11'),
            type: ShiftChangeProposalType::ShiftAdjustment,
            initialStatus: ShiftChangeProposalStatus::PendingApproval,
            initiatorStaffId: $staffId,
            initiatorUserId: $user->getId(),
            partnerStaffId: null,
            initiatorOriginalSummary: '08:00-16:00',
            initiatorProposedBlock1: new ShiftBlockRecord(8, 30, 16, 30),
            initiatorProposedBlock2: null,
            partnerOriginalSummary: null,
            partnerProposedBlock1: null,
            partnerProposedBlock2: null,
            reason: 'Rotation Proposal',
            coverageWarningSummary: null,
            createdAt: $now,
        ));
        $this->entityManager->flush();

        /** @var NotificationDispatcherInterface $dispatcher */
        $dispatcher = static::getContainer()->get(NotificationDispatcherInterface::class);
        $dispatcher->dispatch(new NotificationDispatchItem(
            recipientUserId: $user->getId(),
            facilityId: $facilityId,
            type: NotificationType::SchedulePublished,
            title: 'Rotation Title',
            body: 'Rotation Notification',
            actionUrl: null,
        ));

        // Overwrite raw columns with ciphertexts produced by $oldKey across all 5 slices
        $connection = $this->entityManager->getConnection();
        $oldCreditCipher = $oldCipher->encrypt('Rotation Workspace');
        $oldAbsenceCipher = $oldCipher->encrypt('Rotation Absence');
        $oldTimeCipher = $oldCipher->encrypt('Rotation Time');
        $oldProposalCipher = $oldCipher->encrypt('Rotation Proposal');
        $oldNotifTitleCipher = $oldCipher->encrypt('Rotation Title');
        $oldNotifBodyCipher = $oldCipher->encrypt('Rotation Notification');

        $connection->update('overtime_credits', ['reason' => $oldCreditCipher], ['id' => $creditId]);
        $connection->update('absence_requests', ['employee_note' => $oldAbsenceCipher], ['id' => $absenceId]);
        $connection->update('time_records', ['early_start_reason' => $oldTimeCipher], ['id' => $timeRecordId]);
        $connection->update('shift_change_proposals', ['reason' => $oldProposalCipher], ['id' => $proposalId]);
        $connection->update('user_notifications', [
            'title' => $oldNotifTitleCipher,
            'body' => $oldNotifBodyCipher,
        ], ['recipient_user_id' => $user->getIdString()]);

        /** @var RotateEncryptionKeyHandler $rotateHandler */
        $rotateHandler = static::getContainer()->get(RotateEncryptionKeyHandler::class);

        // 1. Dry-run reports all 6 old-key fields across the 5 slices without changing DB
        $dryResult = $rotateHandler->handle(new RotateEncryptionKeyCommand(
            actor: null,
            oldKey: $oldKey,
            dryRun: true,
            source: 'test',
        ));
        self::assertSame(6, $dryResult->rotatedCount);
        self::assertSame(0, $dryResult->legacyPlaintextCount);
        self::assertSame($oldCreditCipher, $connection->fetchOne('SELECT reason FROM overtime_credits WHERE id = ?', [$creditId]));

        // 2. Live rotation re-encrypts all 6 fields under the active key
        $liveResult = $rotateHandler->handle(new RotateEncryptionKeyCommand(
            actor: null,
            oldKey: $oldKey,
            dryRun: false,
            source: 'test',
        ));
        self::assertSame(6, $liveResult->rotatedCount);

        /** @var SecretEncryptorInterface $activeEncryptor */
        $activeEncryptor = static::getContainer()->get(SecretEncryptorInterface::class);
        $newCreditCipher = $connection->fetchOne('SELECT reason FROM overtime_credits WHERE id = ?', [$creditId]);
        self::assertNotSame($oldCreditCipher, $newCreditCipher);
        self::assertFalse($activeEncryptor->needsReEncryption($newCreditCipher));

        $this->entityManager->clear();
        self::assertSame('Rotation Workspace', $creditRepo->findById($facilityId, $creditId)?->reason);
        self::assertSame('Rotation Absence', $this->entityManager->find(AbsenceRequestEntity::class, $absenceId)?->getEmployeeNote());
        self::assertSame('Rotation Time', $this->entityManager->find(TimeRecordEntity::class, $timeRecordId)?->getEarlyStartReason());
        self::assertSame('Rotation Proposal', $this->entityManager->find(ShiftChangeProposalEntity::class, $proposalId)?->getReason());
        /** @var list<NotificationEntity> $notifs */
        $notifs = $this->entityManager->getRepository(NotificationEntity::class)->findBy(['recipientUserId' => $user->getIdString()]);
        self::assertCount(1, $notifs);
        self::assertSame('Rotation Title', $notifs[0]->getTitle());
        self::assertSame('Rotation Notification', $notifs[0]->getBody());
    }
}
