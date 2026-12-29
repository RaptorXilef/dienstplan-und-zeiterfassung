<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\AbsenceRequests\Application\Cancellation\DecideAbsenceCancellationCommand;
use App\AbsenceRequests\Application\Cancellation\DecideAbsenceCancellationHandler;
use App\AbsenceRequests\Application\Port\AbsenceRequestRepositoryInterface;
use App\AbsenceRequests\Application\Port\SickLeaveRecordRepositoryInterface;
use App\AbsenceRequests\Application\RecordSickLeave\RecordSickLeaveRangeCommand;
use App\AbsenceRequests\Application\RecordSickLeave\RecordSickLeaveRangeHandler;
use App\AbsenceRequests\Application\SelfSickReport\RequestSickCertificateCommand;
use App\AbsenceRequests\Application\SelfSickReport\RequestSickCertificateHandler;
use App\AbsenceRequests\Application\SelfSickReport\SubmitSelfSickReportCommand;
use App\AbsenceRequests\Application\SelfSickReport\SubmitSelfSickReportHandler;
use App\AbsenceRequests\Domain\AbsenceRequestType;
use App\AbsenceRequests\Domain\SickLeaveType;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\AbsenceRequestEntity;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\SickLeaveRecordEntity;
use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityAreaSummary;
use App\Contracts\Facility\OvertimeCalculationSource;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WeekScopedWorkspaceRepositoryInterface;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\Facility\Application\ManageAreas\CreateAreaCommand;
use App\Facility\Application\ManageAreas\CreateAreaHandler;
use App\Identity\Application\Port\SecurityAuditLogRepositoryInterface;
use App\Identity\Domain\SecurityAuditAction;
use App\Reporting\Application\Dashboard\BuildFacilityDashboardHandler;
use App\Reporting\Application\Dashboard\BuildFacilityDashboardQuery;
use App\Reporting\Application\EmployeeTimesheet\BuildBulkMonthlyTimesheetHandler;
use App\Reporting\Application\EmployeeTimesheet\BuildBulkMonthlyTimesheetQuery;
use App\Reporting\Application\EmployeeTimesheet\BuildEmployeeTimesheetHandler;
use App\Reporting\Application\EmployeeTimesheet\BuildEmployeeTimesheetQuery;
use App\Reporting\Application\Port\DuplicateTimesheetSignatureRevisionException;
use App\Reporting\Application\Port\TimesheetSignatureRepositoryInterface;
use App\Reporting\Application\Signature\SignTimesheetCommand;
use App\Reporting\Application\Signature\SignTimesheetHandler;
use App\Reporting\Application\WeeklySchedulePdf\BuildWeeklySchedulePdfHandler;
use App\Reporting\Application\WeeklySchedulePdf\BuildWeeklySchedulePdfQuery;
use App\Reporting\Domain\TimesheetSignatureMode;
use App\Reporting\Domain\TimesheetSignatureStatus;
use App\Reporting\Infrastructure\Persistence\Entity\TimesheetSignatureEntity;
use App\SharedKernel\Domain\IsoWeek;
use App\SharedKernel\Domain\StaffId;
use App\ShiftPlanning\Application\PublishMultipleWeeks\PublishMultipleWeeksCommand;
use App\ShiftPlanning\Application\PublishMultipleWeeks\PublishMultipleWeeksHandler;
use App\ShiftPlanning\Application\PublishWeekSchedule\PublishWeekScheduleCommand;
use App\ShiftPlanning\Application\PublishWeekSchedule\PublishWeekScheduleHandler;
use App\ShiftPlanning\Application\SaveWeekSchedule\DayScheduleInput;
use App\ShiftPlanning\Application\SaveWeekSchedule\EmployeeWeekInput;
use App\ShiftPlanning\Application\SaveWeekSchedule\SaveWeekScheduleCommand;
use App\ShiftPlanning\Application\SaveWeekSchedule\SaveWeekScheduleHandler;
use App\Tests\Support\MutableClock;
use App\TimeTracking\Application\ClockAction\ClockActionCommand;
use App\TimeTracking\Application\ClockAction\ClockActionHandler;
use App\TimeTracking\Application\Port\DuplicateTimeRecordException;
use App\TimeTracking\Application\Port\TimeRecordRepositoryInterface;
use App\TimeTracking\Domain\PunchAction;
use App\TimeTracking\Infrastructure\Persistence\Entity\TimeRecordEntity;

final class Phase28C2AuditConcurrencyAndWeekendPdfTest extends DatabaseWebTestCase
{
    protected function tearDown(): void
    {
        if (static::getContainer()->has(MutableClock::class)) {
            /** @var MutableClock $clock */
            $clock = static::getContainer()->get(MutableClock::class);
            $clock->reset();
        }

        parent::tearDown();
    }

    public function testRb02ActorIndependentEesSignatureAcrossAllRolesAndDraftEdits(): void
    {
        $this->client->disableReboot();

        $berlin = new \DateTimeZone('Europe/Berlin');
        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $clock->setNow(new \DateTimeImmutable('2026-12-10 09:00:00', $berlin));

        $carrier = $this->createCarrier('Traeger RB02');
        $carrier->updateEesVisibilityPolicy(true, true, true);
        $this->entityManager->flush();
        $facility = $this->createFacility('Kita RB02', planningYear: 2026, carrierId: $carrier->getId());

        /** @var CreateAreaHandler $areaHandler */
        $areaHandler = static::getContainer()->get(CreateAreaHandler::class);
        $area = $areaHandler->handle(new CreateAreaCommand($facility->getId(), 'Krippe', 0));

        $staffId = StaffId::fromString('019c28c2-0000-7000-8000-000000000001');
        $week46 = IsoWeek::fromDate(new \DateTimeImmutable('2026-11-10', $berlin));

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $workspaceRepo->save(new WorkspaceSnapshot(
            facilityId: $facility->getId(),
            planningYear: 2026,
            facilityName: $facility->getName(),
            facilityType: $facility->getType(),
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [new FacilityAreaSummary($area->getId(), $facility->getId(), 'Krippe', 0)],
            staffMembers: [
                new StaffMemberRecord(
                    id: $staffId,
                    displayName: 'Erika EesTest',
                    personnelNumber: 'PN-RB02',
                    areaId: $area->getId(),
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
                ),
            ],
            weeks: [
                (new WeekScheduleRecord(
                    weekNumber: $week46->week,
                    employeeRows: [
                        new EmployeeWeekRecord($staffId, [
                            1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 16, 30)),
                            2 => new DayEntryRecord(2, new ShiftBlockRecord(8, 0, 16, 30)),
                            3 => new DayEntryRecord(3, new ShiftBlockRecord(8, 0, 16, 30)),
                            4 => new DayEntryRecord(4, new ShiftBlockRecord(8, 0, 16, 30)),
                            5 => new DayEntryRecord(5, new ShiftBlockRecord(8, 0, 16, 30)),
                        ]),
                    ],
                ))->markPublished(new \DateTimeImmutable('2026-11-01 08:00:00', new \DateTimeZone('UTC')), 'test-pub'),
            ],
        ));

        $employee = $this->createUser('rb02-emp@example.test', 'Erika EesTest', 'Password123!', UserRole::Mitarbeiter, facilityId: $facility->getId(), linkedStaffId: $staffId);
        $leitung = $this->createUser('rb02-leitung@example.test', 'Lukas Leitung', 'Password123!', UserRole::Leitung, facilityId: $facility->getId());
        $carrierUser = $this->createUser('rb02-carrier@example.test', 'Carsten Traeger', 'Password123!', UserRole::Carrier, carrierId: $carrier->getId());
        $admin = $this->createUser('rb02-admin@example.test', 'Ada Admin', 'Password123!', UserRole::Admin);

        /** @var SignTimesheetHandler $signHandler */
        $signHandler = static::getContainer()->get(SignTimesheetHandler::class);
        $signed = $signHandler->handle(new SignTimesheetCommand(
            facilityId: $facility->getId(),
            staffId: $staffId,
            year: 2026,
            month: 11,
            actor: $employee,
            signatureMode: TimesheetSignatureMode::TypedName,
            confirmAccuracy: true,
            typedName: 'Erika EesTest',
        ));
        self::assertFalse($signed->alreadySigned);

        // Manager saves an UNPUBLISHED draft edit to week 46 in November 2026
        /** @var SaveWeekScheduleHandler $saveHandler */
        $saveHandler = static::getContainer()->get(SaveWeekScheduleHandler::class);
        $saveHandler->handle(new SaveWeekScheduleCommand(
            facilityId: $facility->getId(),
            year: 2026,
            weekNumber: $week46->week,
            actor: $leitung,
            employeeRows: [
                new EmployeeWeekInput($staffId, [
                    1 => new DayScheduleInput('08:00', '17:30'), // +60m draft edit, NOT published!
                    2 => new DayScheduleInput('08:00', '16:30'),
                    3 => new DayScheduleInput('08:00', '16:30'),
                    4 => new DayScheduleInput('08:00', '16:30'),
                    5 => new DayScheduleInput('08:00', '16:30'),
                ]),
            ],
        ));

        /** @var BuildEmployeeTimesheetHandler $tsHandler */
        $tsHandler = static::getContainer()->get(BuildEmployeeTimesheetHandler::class);
        /** @var BuildBulkMonthlyTimesheetHandler $bulkHandler */
        $bulkHandler = static::getContainer()->get(BuildBulkMonthlyTimesheetHandler::class);

        // ALL roles + Bulk Monthly Timesheet MUST still see Valid (identical canonical hash!)
        foreach ([$employee, $leitung, $carrierUser, $admin] as $actor) {
            $view = $tsHandler->handle(new BuildEmployeeTimesheetQuery($facility->getId(), $staffId, 2026, 11, $actor));
            self::assertSame(
                TimesheetSignatureStatus::Valid,
                $view->signatureSummary?->status,
                sprintf('Expected Valid EES status for role %s while draft is unpublished.', $actor->highestRole()->value),
            );
            self::assertSame($signed->signature->getSnapshotHashSha256(), $view->signatureSummary->fullHash);
            if ($actor !== $employee) {
                self::assertTrue($view->hasUnpublishedDraftsInMonth);
            }
        }

        $bulkView = $bulkHandler->handle(new BuildBulkMonthlyTimesheetQuery($facility->getId(), 2026, 11, $leitung));
        self::assertCount(1, $bulkView->timesheets);
        self::assertSame(TimesheetSignatureStatus::Valid, $bulkView->timesheets[0]->signatureSummary?->status);
        self::assertTrue($bulkView->hasUnpublishedDraftsInMonth);

        // Now PUBLISH the draft edit -> ALL roles & Bulk flip to ChangedAfterSignature consistently!
        /** @var PublishWeekScheduleHandler $publishHandler */
        $publishHandler = static::getContainer()->get(PublishWeekScheduleHandler::class);
        $publishHandler->handle(new PublishWeekScheduleCommand($facility->getId(), 2026, $week46->week, $leitung));

        foreach ([$employee, $leitung, $carrierUser, $admin] as $actor) {
            $afterPublish = $tsHandler->handle(new BuildEmployeeTimesheetQuery($facility->getId(), $staffId, 2026, 11, $actor));
            self::assertSame(TimesheetSignatureStatus::ChangedAfterSignature, $afterPublish->signatureSummary?->status);
        }
        $bulkAfter = $bulkHandler->handle(new BuildBulkMonthlyTimesheetQuery($facility->getId(), 2026, 11, $leitung));
        self::assertSame(TimesheetSignatureStatus::ChangedAfterSignature, $bulkAfter->timesheets[0]->signatureSummary?->status);

        // Also verify Dashboard EES reminders in Tracked-Time mode: after re-signing November in Tracked-Time mode,
        // adding an unpublished draft edit to week 46 must NOT trigger a false "ChangedAfterSignature" dashboard reminder!
        $facility->updateSettings(
            name: $facility->getName(),
            type: $facility->getType(),
            planningYear: 2026,
            breakCalculationMode: BreakCalculationSetting::MinuteExact->value,
            defaultViewDetailLevel: 3,
            timeTrackingEnabled: true,
            overtimeCalculationSource: OvertimeCalculationSource::TrackedTime,
        );
        $this->entityManager->flush();

        $resigned = $signHandler->handle(new SignTimesheetCommand(
            facilityId: $facility->getId(),
            staffId: $staffId,
            year: 2026,
            month: 11,
            actor: $employee,
            signatureMode: TimesheetSignatureMode::TypedName,
            confirmAccuracy: true,
            typedName: 'Erika EesTest',
        ));
        self::assertTrue($resigned->wasResignAfterChange);

        $saveHandler->handle(new SaveWeekScheduleCommand(
            facilityId: $facility->getId(),
            year: 2026,
            weekNumber: $week46->week,
            actor: $leitung,
            facilityDayNotices: [3 => 'Feiertag'], // unpublished draft notice!
        ));

        /** @var BuildFacilityDashboardHandler $dashboardHandler */
        $dashboardHandler = static::getContainer()->get(BuildFacilityDashboardHandler::class);
        $dashboard = $dashboardHandler->handle(new BuildFacilityDashboardQuery($facility->getId(), $employee));
        self::assertNotNull($dashboard->employeeSection);
        foreach ($dashboard->employeeSection->eesReminders as $rem) {
            if ($rem->year === 2026 && $rem->month === 11) {
                self::assertFalse($rem->changedAfterSignature);
            }
        }
    }

    public function testH05ConcurrencyProtectionForEesKioskAndScheduleSaves(): void
    {
        $this->client->disableReboot();

        $berlin = new \DateTimeZone('Europe/Berlin');
        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $clock->setNow(new \DateTimeImmutable('2026-12-10 08:00:00', $berlin));

        $facility = $this->createFacility('Kita H05', planningYear: 2026);
        $facility->updateSettings(
            name: $facility->getName(),
            type: $facility->getType(),
            planningYear: 2026,
            breakCalculationMode: BreakCalculationSetting::MinuteExact->value,
            defaultViewDetailLevel: 3,
            timeTrackingEnabled: true,
            overtimeCalculationSource: OvertimeCalculationSource::TrackedTime,
        );
        $this->entityManager->flush();

        $staffId = StaffId::fromString('019c28c2-0000-7000-8000-000000000002');
        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $workspaceRepo->save(new WorkspaceSnapshot(
            facilityId: $facility->getId(),
            planningYear: 2026,
            facilityName: $facility->getName(),
            facilityType: $facility->getType(),
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            staffMembers: [
                new StaffMemberRecord($staffId, 'Klara Concurrency', 'PN-H05', null, false, 5, 40.0, 30.0, 0.0, 0, 0.0, 0.0, 0, true),
            ],
            weeks: [
                new WeekScheduleRecord(2, employeeRows: [
                    new EmployeeWeekRecord($staffId, [1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 16, 0))]),
                ]),
            ],
        ));

        $leitung = $this->createUser('h05-leitung@example.test', 'Leitung H05', 'Password123!', UserRole::Leitung, facilityId: $facility->getId());
        $employee = $this->createUser('h05-emp@example.test', 'Klara Concurrency', 'Password123!', UserRole::Mitarbeiter, facilityId: $facility->getId(), linkedStaffId: $staffId);

        // 1. Schedule HTTP 409 Conflict on stale expectedServerRevision + week-scoped save preserves concurrent Week 3!
        $this->loginUserWithMfa($leitung);
        $week2Url = sprintf('/facilities/%s/schedule/2026/2', $facility->getIdString());
        $crawler = $this->client->request('GET', $week2Url);
        self::assertResponseIsSuccessful();
        $csrf = (string) $crawler->filter('[data-schedule-matrix]')->attr('data-csrf-token');
        $initialRevision = (string) $crawler->filter('[data-schedule-matrix]')->attr('data-server-revision');
        self::assertNotSame('', $initialRevision);

        // Another user concurrently writes Week 3 directly via week-scoped persistence
        /** @var WeekScopedWorkspaceRepositoryInterface $weekScopedRepo */
        $weekScopedRepo = static::getContainer()->get(WeekScopedWorkspaceRepositoryInterface::class);
        $weekScopedRepo->saveWeek(
            $facility->getId(),
            2026,
            new WeekScheduleRecord(3, employeeRows: [
                new EmployeeWeekRecord($staffId, [2 => new DayEntryRecord(2, new ShiftBlockRecord(9, 0, 17, 0))]),
            ]),
        );

        // Save Week 2 with valid revision -> succeeds AND leaves Week 3 intact!
        $payload = [
            'selectedAreaId' => null,
            'detailLevel' => 4,
            'expectedServerRevision' => $initialRevision,
            'rows' => [[
                'staffId' => $staffId->toString(),
                'days' => ['1' => ['dayOfWeek' => 1, 'block1Start' => '08:00', 'block1End' => '16:30']],
            ]],
        ];
        $this->client->request(
            'POST',
            $week2Url.'/save',
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $csrf],
            content: json_encode($payload, JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();

        $this->entityManager->clear();
        $reloadedSnapshot = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($reloadedSnapshot);
        $weekNumbers = array_map(static fn (WeekScheduleRecord $w): int => $w->weekNumber, $reloadedSnapshot->weeks);
        sort($weekNumbers);
        self::assertSame([2, 3], $weekNumbers, 'Saving Week 2 must NEVER delete concurrent Week 3.');

        // Re-submitting with stale $initialRevision returns HTTP 409 Conflict JSON!
        $this->client->request(
            'POST',
            $week2Url.'/save',
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $csrf],
            content: json_encode($payload, JSON_THROW_ON_ERROR),
        );
        self::assertResponseStatusCodeSame(409);
        /** @var array{error: string, code: string} $conflictJson */
        $conflictJson = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('schedule_conflict', $conflictJson['code']);
        self::assertStringContainsString('neu', $conflictJson['error']);

        // 2. Kiosk first CheckIn duplicate insert race throws DuplicateTimeRecordException at repo & resets EM cleanly!
        /** @var ClockActionHandler $clockHandler */
        $clockHandler = static::getContainer()->get(ClockActionHandler::class);
        $firstRecord = $clockHandler->handle(new ClockActionCommand($facility->getId(), PunchAction::CheckIn, $employee));
        self::assertSame('working', $firstRecord->getStatus()->value);

        /** @var TimeRecordRepositoryInterface $timeRecordRepo */
        $timeRecordRepo = static::getContainer()->get(TimeRecordRepositoryInterface::class);
        $dupPunchCaught = false;
        try {
            $timeRecordRepo->save(new TimeRecordEntity(
                id: '019c28c2-0000-7000-8000-000000000202',
                facilityId: $facility->getId(),
                staffId: $staffId,
                workDate: new \DateTimeImmutable('2026-12-10 00:00:00', $berlin),
                now: new \DateTimeImmutable('2026-12-10 08:00:00', $berlin),
            ));
        } catch (DuplicateTimeRecordException) {
            $dupPunchCaught = true;
        }
        self::assertTrue($dupPunchCaught, 'Expected DuplicateTimeRecordException on duplicate (facility, staff, work_date).');
        // Verify repository recovers immediately after unique-constraint violation (EM was reset cleanly!)
        $reloadedPunch = $timeRecordRepo->findByFacilityStaffAndDate($facility->getId(), $staffId, new \DateTimeImmutable('2026-12-10', $berlin));
        self::assertNotNull($reloadedPunch);
        self::assertSame($firstRecord->getId(), $reloadedPunch->getId());

        // 3. EES DB unique index rejects duplicate (facility_id, staff_id, year, month, revision) & resets EM cleanly!
        /** @var TimesheetSignatureRepositoryInterface $sigRepo */
        $sigRepo = static::getContainer()->get(TimesheetSignatureRepositoryInterface::class);
        $hash = str_repeat('a', 64);
        $nowUtc = new \DateTimeImmutable('2026-12-10 08:00:00', new \DateTimeZone('UTC'));
        $sigRepo->save(new TimesheetSignatureEntity(
            id: '019c28c2-0000-7000-8000-000000000101',
            facilityId: $facility->getId(),
            staffId: $staffId,
            year: 2026,
            month: 11,
            signerUserId: $employee->getActorUserId(),
            signerNameSnapshot: 'Klara Concurrency',
            signedAtUtc: $nowUtc,
            signedTimezone: TimesheetSignatureEntity::DEFAULT_TIMEZONE,
            snapshotVersion: 'v1',
            snapshotHashSha256: $hash,
            snapshotPayloadJson: '{}',
            confirmationText: BuildEmployeeTimesheetHandler::VERIFICATION_STATEMENT,
            signatureMode: TimesheetSignatureMode::TypedName,
            signatureTypedName: 'Klara Concurrency',
            revision: 1,
        ));

        $duplicateCaught = false;
        try {
            $sigRepo->save(new TimesheetSignatureEntity(
                id: '019c28c2-0000-7000-8000-000000000102',
                facilityId: $facility->getId(),
                staffId: $staffId,
                year: 2026,
                month: 11,
                signerUserId: $employee->getActorUserId(),
                signerNameSnapshot: 'Klara Concurrency',
                signedAtUtc: $nowUtc,
                signedTimezone: TimesheetSignatureEntity::DEFAULT_TIMEZONE,
                snapshotVersion: 'v1',
                snapshotHashSha256: $hash,
                snapshotPayloadJson: '{}',
                confirmationText: BuildEmployeeTimesheetHandler::VERIFICATION_STATEMENT,
                signatureMode: TimesheetSignatureMode::TypedName,
                signatureTypedName: 'Klara Concurrency',
                revision: 1,
            ));
        } catch (DuplicateTimesheetSignatureRevisionException) {
            $duplicateCaught = true;
        }
        self::assertTrue($duplicateCaught, 'Expected DuplicateTimesheetSignatureRevisionException on duplicate revision.');
        $reloadedSig = $sigRepo->findActiveForMonth($facility->getId(), $staffId, 2026, 11);
        self::assertNotNull($reloadedSig);
        self::assertSame('019c28c2-0000-7000-8000-000000000101', $reloadedSig->getId());
    }

    public function testM01EesPostSignatureAuditEmitsForSickLeaveCertificateCancellationAndFacilityNotices(): void
    {
        $berlin = new \DateTimeZone('Europe/Berlin');
        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $clock->setNow(new \DateTimeImmutable('2026-12-10 09:00:00', $berlin));

        $facility = $this->createFacility('Kita M01 Audit', planningYear: 2026);

        $staffId = StaffId::fromString('019c28c2-0000-7000-8000-000000000003');
        $week46 = IsoWeek::fromDate(new \DateTimeImmutable('2026-11-10', $berlin));

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $workspaceRepo->save(new WorkspaceSnapshot(
            facilityId: $facility->getId(),
            planningYear: 2026,
            facilityName: $facility->getName(),
            facilityType: $facility->getType(),
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            staffMembers: [
                new StaffMemberRecord($staffId, 'Mona Audit', 'PN-M01', null, false, 5, 40.0, 30.0, 0.0, 0, 0.0, 0.0, 0, true),
            ],
            weeks: [
                (new WeekScheduleRecord(
                    weekNumber: $week46->week,
                    employeeRows: [
                        new EmployeeWeekRecord($staffId, [
                            1 => new DayEntryRecord(1, dayNote: 'Urlaub'),
                            2 => new DayEntryRecord(2, new ShiftBlockRecord(8, 0, 16, 30)),
                            3 => new DayEntryRecord(3, new ShiftBlockRecord(8, 0, 16, 30)),
                            4 => new DayEntryRecord(4, new ShiftBlockRecord(8, 0, 16, 30)),
                            5 => new DayEntryRecord(5, new ShiftBlockRecord(8, 0, 16, 30)),
                        ]),
                    ],
                ))->markPublished(new \DateTimeImmutable('2026-11-01 08:00:00', new \DateTimeZone('UTC')), 'test-pub'),
            ],
        ));

        $employee = $this->createUser('m01-emp@example.test', 'Mona Audit', 'Password123!', UserRole::Mitarbeiter, facilityId: $facility->getId(), linkedStaffId: $staffId);
        $leitung = $this->createUser('m01-leitung@example.test', 'Leitung M01', 'Password123!', UserRole::Leitung, facilityId: $facility->getId());

        // Sign November 2026 first so post-signature notifications fire
        /** @var SignTimesheetHandler $signHandler */
        $signHandler = static::getContainer()->get(SignTimesheetHandler::class);
        $signHandler->handle(new SignTimesheetCommand(
            facilityId: $facility->getId(),
            staffId: $staffId,
            year: 2026,
            month: 11,
            actor: $employee,
            signatureMode: TimesheetSignatureMode::TypedName,
            confirmAccuracy: true,
            typedName: 'Mona Audit',
        ));

        // 1. Facility day notice edit in SaveWeekScheduleHandler
        /** @var SaveWeekScheduleHandler $saveHandler */
        $saveHandler = static::getContainer()->get(SaveWeekScheduleHandler::class);
        $saveHandler->handle(new SaveWeekScheduleCommand(
            facilityId: $facility->getId(),
            year: 2026,
            weekNumber: $week46->week,
            actor: $leitung,
            facilityDayNotices: [5 => 'Konzeptionstag'],
        ));

        // 2. Management records sick leave
        /** @var RecordSickLeaveRangeHandler $recordSickHandler */
        $recordSickHandler = static::getContainer()->get(RecordSickLeaveRangeHandler::class);
        $recordSickHandler->handle(new RecordSickLeaveRangeCommand(
            facilityId: $facility->getId(),
            staffId: $staffId,
            sickLeaveType: SickLeaveType::KrankMitAttest,
            startDateIso: '2026-11-10',
            endDateIso: '2026-11-10',
            note: null,
            actor: $leitung,
        ));

        // 3. Employee submits self sick report (KO) -> then management requests certificate (KO -> KA)
        /** @var SubmitSelfSickReportHandler $selfSickHandler */
        $selfSickHandler = static::getContainer()->get(SubmitSelfSickReportHandler::class);
        $selfSickHandler->handle(new SubmitSelfSickReportCommand(
            facilityId: $facility->getId(),
            sickLeaveType: SickLeaveType::Karenztag,
            startDateIso: '2026-11-11',
            endDateIso: '2026-11-11',
            actor: $employee,
        ));

        /** @var SickLeaveRecordRepositoryInterface $sickRepo */
        $sickRepo = static::getContainer()->get(SickLeaveRecordRepositoryInterface::class);
        $karenzRecord = null;
        foreach ($sickRepo->findOverlappingRange($facility->getId(), new \DateTimeImmutable('2026-11-11'), new \DateTimeImmutable('2026-11-11')) as $rec) {
            if ($rec->getSickLeaveType() === SickLeaveType::Karenztag) {
                $karenzRecord = $rec;
                break;
            }
        }
        self::assertInstanceOf(SickLeaveRecordEntity::class, $karenzRecord);

        /** @var RequestSickCertificateHandler $certHandler */
        $certHandler = static::getContainer()->get(RequestSickCertificateHandler::class);
        $certHandler->handle(new RequestSickCertificateCommand(
            facilityId: $facility->getId(),
            sickRecordId: $karenzRecord->getId(),
            note: 'AU bitte nachreichen',
            actor: $leitung,
        ));

        // 4. Approved absence cancellation reverts workspace entry on 2026-11-09 (Urlaub)
        /** @var AbsenceRequestRepositoryInterface $reqRepo */
        $reqRepo = static::getContainer()->get(AbsenceRequestRepositoryInterface::class);
        $now = new \DateTimeImmutable('2026-11-05 10:00:00', new \DateTimeZone('UTC'));
        $req = new AbsenceRequestEntity(
            id: '019c28c2-0000-7000-8000-000000000301',
            facilityId: $facility->getId(),
            staffId: $staffId,
            requestedByUserId: $employee->getActorUserId(),
            type: AbsenceRequestType::Urlaub,
            startDate: new \DateTimeImmutable('2026-11-09'),
            endDate: new \DateTimeImmutable('2026-11-09'),
            createdAt: $now,
        );
        $req->approve($leitung->getActorUserId(), $leitung->getDisplayName(), $now, 'Genehmigt');
        $req->requestCancellation($now, 'Doch nicht noetig');
        $reqRepo->save($req);

        /** @var DecideAbsenceCancellationHandler $cancelHandler */
        $cancelHandler = static::getContainer()->get(DecideAbsenceCancellationHandler::class);
        $cancelHandler->handle(new DecideAbsenceCancellationCommand(
            facilityId: $facility->getId(),
            requestId: $req->getId(),
            decision: DecideAbsenceCancellationCommand::DECISION_APPROVE,
            decisionReason: 'Storno ok',
            actor: $leitung,
        ));

        /** @var SecurityAuditLogRepositoryInterface $auditRepo */
        $auditRepo = static::getContainer()->get(SecurityAuditLogRepositoryInterface::class);
        $auditSources = [];
        foreach ($auditRepo->findLatest(100) as $log) {
            if ($log->getAction() === SecurityAuditAction::TimesheetModifiedAfterSignature->value) {
                $meta = $log->getMetadata();
                if (isset($meta['source']) && is_string($meta['source'])) {
                    $auditSources[] = $meta['source'];
                }
            }
        }

        self::assertContains('shift_planning.save_week_schedule', $auditSources);
        self::assertContains('absence_requests.record_sick_leave', $auditSources);
        self::assertContains('absence_requests.self_sick_report', $auditSources);
        self::assertContains('absence_requests.request_sick_certificate', $auditSources);
        self::assertContains('absence_requests.approve_cancellation', $auditSources);
    }

    public function testM04WeekendApprovedAbsenceBadgesAppearInWeeklySchedulePdf(): void
    {
        $facility = $this->createFacility('Kita M04 WeekendPDF', planningYear: 2026);
        /** @var CreateAreaHandler $areaHandler */
        $areaHandler = static::getContainer()->get(CreateAreaHandler::class);
        $area = $areaHandler->handle(new CreateAreaCommand($facility->getId(), 'Elementar', 0));

        $staffId = StaffId::fromString('019c28c2-0000-7000-8000-000000000004');
        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $workspaceRepo->save(new WorkspaceSnapshot(
            facilityId: $facility->getId(),
            planningYear: 2026,
            facilityName: $facility->getName(),
            facilityType: $facility->getType(),
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [new FacilityAreaSummary($area->getId(), $facility->getId(), 'Elementar', 0)],
            staffMembers: [
                new StaffMemberRecord($staffId, 'Wanda Wochenende', 'PN-M04', $area->getId(), false, 5, 40.0, 30.0, 0.0, 0, 0.0, 0.0, 0, true),
            ],
            weeks: [
                new WeekScheduleRecord(10, employeeRows: [
                    new EmployeeWeekRecord($staffId, [
                        1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 16, 30)),
                    ]),
                ]),
            ],
        ));

        $leitung = $this->createUser('m04-leitung@example.test', 'Leitung M04', 'Password123!', UserRole::Leitung, facilityId: $facility->getId());
        $employee = $this->createUser('m04-emp@example.test', 'Wanda Wochenende', 'Password123!', UserRole::Mitarbeiter, facilityId: $facility->getId(), linkedStaffId: $staffId);

        // KW 10 / 2026: Mon 2026-03-02 .. Sat 2026-03-07 .. Sun 2026-03-08
        /** @var AbsenceRequestRepositoryInterface $reqRepo */
        $reqRepo = static::getContainer()->get(AbsenceRequestRepositoryInterface::class);
        $now = new \DateTimeImmutable('2026-03-01 09:00:00', new \DateTimeZone('UTC'));
        $weekendReq = new AbsenceRequestEntity(
            id: '019c28c2-0000-7000-8000-000000000401',
            facilityId: $facility->getId(),
            staffId: $staffId,
            requestedByUserId: $employee->getActorUserId(),
            type: AbsenceRequestType::Urlaub,
            startDate: new \DateTimeImmutable('2026-03-06'),
            endDate: new \DateTimeImmutable('2026-03-08'),
            createdAt: $now,
        );
        $weekendReq->approve($leitung->getActorUserId(), $leitung->getDisplayName(), $now, 'Genehmigt');
        $reqRepo->save($weekendReq);

        /** @var BuildWeeklySchedulePdfHandler $pdfHandler */
        $pdfHandler = static::getContainer()->get(BuildWeeklySchedulePdfHandler::class);
        $pdfView = $pdfHandler->handle(new BuildWeeklySchedulePdfQuery(
            facilityId: $facility->getId(),
            year: 2026,
            weekNumber: 10,
            actor: $leitung,
            showWeekend: true,
        ));

        self::assertTrue($pdfView->showWeekend);
        self::assertCount(1, $pdfView->areaGroups);
        $row = $pdfView->areaGroups[0]->rows[0];
        self::assertArrayHasKey(6, $row->days);
        self::assertArrayHasKey(7, $row->days);
        self::assertNotNull($row->days[6]->absenceBadgeLabel);
        self::assertStringContainsString('Urlaub', $row->days[6]->absenceBadgeLabel);
        self::assertNotNull($row->days[7]->absenceBadgeLabel);
        self::assertStringContainsString('Urlaub', $row->days[7]->absenceBadgeLabel);
    }

    public function testPublishingPreExistingDraftOverSignedMonthEmitsEesAuditEntries(): void
    {
        $berlin = new \DateTimeZone('Europe/Berlin');
        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $clock->setNow(new \DateTimeImmutable('2026-12-10 09:00:00', $berlin));

        $facility = $this->createFacility('Kita Publish EES Audit', planningYear: 2026);
        $staffId = StaffId::fromString('019c28c2-0000-7000-8000-000000000005');
        $week45 = IsoWeek::fromDate(new \DateTimeImmutable('2026-11-04', $berlin));
        $week46 = IsoWeek::fromDate(new \DateTimeImmutable('2026-11-11', $berlin));

        // Seed 2 already-published weeks with pre-existing UNPUBLISHED draft edits BEFORE employee signs!
        $publishedAt = new \DateTimeImmutable('2026-11-01 08:00:00', new \DateTimeZone('UTC'));
        $week45Published = (new WeekScheduleRecord(
            weekNumber: $week45->week,
            employeeRows: [
                new EmployeeWeekRecord($staffId, [
                    1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 16, 30)),
                ]),
            ],
        ))->markPublished($publishedAt, 'initial-pub')->withDraftContent(
            facilityDayNotices: [],
            employeeRows: [
                new EmployeeWeekRecord($staffId, [
                    1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 17, 0)),
                ]),
            ],
        );

        $week46Published = (new WeekScheduleRecord(
            weekNumber: $week46->week,
            employeeRows: [
                new EmployeeWeekRecord($staffId, [
                    2 => new DayEntryRecord(2, new ShiftBlockRecord(8, 0, 16, 30)),
                ]),
            ],
        ))->markPublished($publishedAt, 'initial-pub')->withDraftContent(
            facilityDayNotices: [4 => 'Konzeptionstag'],
            employeeRows: [
                new EmployeeWeekRecord($staffId, [
                    2 => new DayEntryRecord(2, new ShiftBlockRecord(8, 0, 16, 30)),
                ]),
            ],
        );

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $workspaceRepo->save(new WorkspaceSnapshot(
            facilityId: $facility->getId(),
            planningYear: 2026,
            facilityName: $facility->getName(),
            facilityType: $facility->getType(),
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            staffMembers: [
                new StaffMemberRecord($staffId, 'Paula Publish', 'PN-PUB', null, false, 5, 40.0, 30.0, 0.0, 0, 0.0, 0.0, 0, true),
            ],
            weeks: [$week45Published, $week46Published],
        ));

        $employee = $this->createUser('pub-emp@example.test', 'Paula Publish', 'Password123!', UserRole::Mitarbeiter, facilityId: $facility->getId(), linkedStaffId: $staffId);
        $leitung = $this->createUser('pub-leitung@example.test', 'Leitung Publish', 'Password123!', UserRole::Leitung, facilityId: $facility->getId());

        // Employee signs November 2026 (hashes the currently published snapshot!)
        /** @var SignTimesheetHandler $signHandler */
        $signHandler = static::getContainer()->get(SignTimesheetHandler::class);
        $signHandler->handle(new SignTimesheetCommand(
            facilityId: $facility->getId(),
            staffId: $staffId,
            year: 2026,
            month: 11,
            actor: $employee,
            signatureMode: TimesheetSignatureMode::TypedName,
            confirmAccuracy: true,
            typedName: 'Paula Publish',
        ));

        // 1. Single-week publish releases week 45's pre-existing draft -> must emit timesheet.modified_after_signature!
        /** @var PublishWeekScheduleHandler $publishSingle */
        $publishSingle = static::getContainer()->get(PublishWeekScheduleHandler::class);
        $publishSingle->handle(new PublishWeekScheduleCommand($facility->getId(), 2026, $week45->week, $leitung));

        // 2. Multi-week publish releases week 46's pre-existing facilityDayNotice draft -> must also emit audit entry!
        /** @var PublishMultipleWeeksHandler $publishMulti */
        $publishMulti = static::getContainer()->get(PublishMultipleWeeksHandler::class);
        $publishMulti->handle(new PublishMultipleWeeksCommand(
            facilityId: $facility->getId(),
            weekKeys: [$week46->format()],
            actor: $leitung,
        ));

        /** @var SecurityAuditLogRepositoryInterface $auditRepo */
        $auditRepo = static::getContainer()->get(SecurityAuditLogRepositoryInterface::class);
        $auditSources = [];
        foreach ($auditRepo->findLatest(100) as $log) {
            if ($log->getAction() === SecurityAuditAction::TimesheetModifiedAfterSignature->value) {
                $meta = $log->getMetadata();
                if (isset($meta['source']) && is_string($meta['source'])) {
                    $auditSources[] = $meta['source'];
                }
            }
        }

        self::assertContains('shift_planning.publish_week_schedule', $auditSources);
        self::assertContains('shift_planning.publish_multiple_weeks', $auditSources);
    }
}
