<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\AbsenceRequests\Application\Port\AbsenceRequestRepositoryInterface;
use App\AbsenceRequests\Application\Port\RemoteWorkRequestRepositoryInterface;
use App\AbsenceRequests\Application\Port\TimeCorrectionRequestRepositoryInterface;
use App\AbsenceRequests\Domain\AbsenceRequestStatus;
use App\AbsenceRequests\Domain\AbsenceRequestType;
use App\AbsenceRequests\Domain\RemoteWorkRequestStatus;
use App\AbsenceRequests\Domain\TimeCorrectionRequestStatus;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\AbsenceRequestEntity;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\RemoteWorkAuthorizationRequestEntity;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\TimeCorrectionRequestEntity;
use App\Automation\Application\AutoSchedule\AutoScheduleDraftStoreInterface;
use App\Automation\Application\AutoSchedule\GenerateAutoScheduleDraftCommand;
use App\Automation\Application\AutoSchedule\GenerateAutoScheduleDraftHandler;
use App\Automation\Application\AutoSchedule\StoredAutoScheduleDraft;
use App\Automation\Domain\ApplyConflictMode;
use App\Contracts\Automation\CoverageStatus;
use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Security\Permission;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\AutomationConfigRecord;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffingRuleRecord;
use App\Contracts\Workspace\StaffingRuleScopeMode;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\StaffSecondmentLookupInterface;
use App\Contracts\Workspace\StaffTransferRepositoryInterface;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\Facility\Application\ManageAreas\CreateAreaCommand;
use App\Facility\Application\ManageAreas\CreateAreaHandler;
use App\Identity\Application\Port\SecurityAuditLogRepositoryInterface;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Infrastructure\Persistence\Entity\SecurityAuditLogEntity;
use App\Reporting\Application\EmployeeTimesheet\BuildBulkMonthlyTimesheetHandler;
use App\Reporting\Application\EmployeeTimesheet\BuildBulkMonthlyTimesheetQuery;
use App\Reporting\Application\EmployeeTimesheet\BuildEmployeeTimesheetHandler;
use App\Reporting\Application\EmployeeTimesheet\BuildEmployeeTimesheetQuery;
use App\Reporting\Application\EmployeeTimesheet\UpdateTimesheetRemarksCommand;
use App\Reporting\Application\EmployeeTimesheet\UpdateTimesheetRemarksHandler;
use App\Reporting\Application\Signature\SignTimesheetCommand;
use App\Reporting\Application\Signature\SignTimesheetHandler;
use App\Reporting\Application\YearRollover\ExecuteYearRolloverCommand;
use App\Reporting\Application\YearRollover\ExecuteYearRolloverHandler;
use App\Reporting\Application\YearRollover\YearRolloverOptions;
use App\Reporting\Domain\TimesheetSignatureMode;
use App\Reporting\Domain\TimesheetSignatureStatus;
use App\SharedKernel\Domain\AnnualCutoffDate;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\IdGeneratorInterface;
use App\SharedKernel\Domain\StaffId;
use App\ShiftPlanning\Application\ChangeProposal\ShiftChangeProposalRepositoryInterface;
use App\ShiftPlanning\Application\FillRemainingWeekSchedule\FillRemainingWeekScheduleHandler;
use App\ShiftPlanning\Application\FillRemainingWeekSchedule\FillRemainingWeekScheduleQuery;
use App\ShiftPlanning\Application\PreviewWeekSchedule\PreviewWeekScheduleHandler;
use App\ShiftPlanning\Application\PreviewWeekSchedule\PreviewWeekScheduleQuery;
use App\ShiftPlanning\Application\SaveWeekSchedule\DayScheduleInput;
use App\ShiftPlanning\Application\SaveWeekSchedule\EmployeeWeekInput;
use App\ShiftPlanning\Domain\ChangeProposal\ShiftChangeProposalStatus;
use App\ShiftPlanning\Domain\ChangeProposal\ShiftChangeProposalType;
use App\ShiftPlanning\Infrastructure\Persistence\Entity\ShiftChangeProposalEntity;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberCommand;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberHandler;
use App\StaffManagement\Application\DeleteStaffMember\DeleteStaffMemberCommand;
use App\StaffManagement\Application\DeleteStaffMember\DeleteStaffMemberHandler;
use App\StaffManagement\Application\DeleteStaffMember\StaffHasSignedTimesheetsException;
use App\StaffManagement\Application\Mobility\ApplyDueStaffTransferRelinksHandler;
use App\StaffManagement\Application\Mobility\CancelStaffSecondmentCommand;
use App\StaffManagement\Application\Mobility\CancelStaffSecondmentHandler;
use App\StaffManagement\Application\Mobility\CreateStaffSecondmentCommand;
use App\StaffManagement\Application\Mobility\CreateStaffSecondmentHandler;
use App\StaffManagement\Application\Mobility\TransferStaffMemberCommand;
use App\StaffManagement\Application\Mobility\TransferStaffMemberHandler;
use App\StaffManagement\Application\ToggleStaffActive\ToggleStaffActiveCommand;
use App\StaffManagement\Application\ToggleStaffActive\ToggleStaffActiveHandler;
use App\Tests\Support\MutableClock;

final class Phase29CEesMobilityRolloverWorkflowTest extends DatabaseWebTestCase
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

    public function testS202AndS213DeactivationPreservesSignedEesCascadeAuditAndBlocksDelete(): void
    {
        $this->setClock('2026-04-10 09:00:00');
        $facility = $this->createFacility('Kita EES Integritaet', FacilityType::Kita, 2026);
        $area = $this->createArea($facility->getId(), 'Krippe');
        $staff = $this->createStaff($facility->getId(), 'Hannah EES', $area, '2026-01-01');

        $empUser = $this->createUser('hannah.ees@example.test', 'Hannah EES', 'StrongPass123!', UserRole::Mitarbeiter, $facility->getId(), $staff->id);
        $leadUser = $this->createUser('lead.ees@example.test', 'Lead EES', 'StrongPass123!', UserRole::Leitung, $facility->getId());
        $empActor = $empUser;
        $leadActor = $leadUser;

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $snap = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($snap);

        // Published KW 2 (Jan) and KW 6 (Feb)
        $w2 = (new WeekScheduleRecord(2, employeeRows: [
            new EmployeeWeekRecord($staff->id, [1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 16, 30))]),
        ]))->markPublished(new \DateTimeImmutable('2026-01-01 08:00:00', new \DateTimeZone('UTC')));
        $w6 = (new WeekScheduleRecord(6, employeeRows: [
            new EmployeeWeekRecord($staff->id, [1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 16, 30))]),
        ]))->markPublished(new \DateTimeImmutable('2026-02-01 08:00:00', new \DateTimeZone('UTC')));
        $workspaceRepo->save($snap->withWeeks([$w2, $w6]));

        /** @var SignTimesheetHandler $signHandler */
        $signHandler = static::getContainer()->get(SignTimesheetHandler::class);
        $signJan = $signHandler->handle(new SignTimesheetCommand($facility->getId(), $staff->id, 2026, 1, $empActor, true, TimesheetSignatureMode::TypedName, 'Hannah EES'));
        $signFeb = $signHandler->handle(new SignTimesheetCommand($facility->getId(), $staff->id, 2026, 2, $empActor, true, TimesheetSignatureMode::TypedName, 'Hannah EES'));
        self::assertSame('v2', $signJan->signature->getSnapshotVersion());
        self::assertSame('v2', $signFeb->signature->getSnapshotVersion());

        // S2-02: Deactivate staff on 2026-04-10 -> Jan & Feb MUST remain Valid and included in historical Bulk PDF!
        /** @var ToggleStaffActiveHandler $toggleHandler */
        $toggleHandler = static::getContainer()->get(ToggleStaffActiveHandler::class);
        $deactivated = $toggleHandler->handle(new ToggleStaffActiveCommand($facility->getId(), $staff->id));
        self::assertFalse($deactivated->isActive);

        /** @var BuildEmployeeTimesheetHandler $tsHandler */
        $tsHandler = static::getContainer()->get(BuildEmployeeTimesheetHandler::class);
        $janAfterDeactivate = $tsHandler->handle(new BuildEmployeeTimesheetQuery($facility->getId(), $staff->id, 2026, 1, $leadActor));
        self::assertSame(TimesheetSignatureStatus::Valid, $janAfterDeactivate->signatureSummary?->status);

        /** @var BuildBulkMonthlyTimesheetHandler $bulkHandler */
        $bulkHandler = static::getContainer()->get(BuildBulkMonthlyTimesheetHandler::class);
        $bulkJan = $bulkHandler->handle(new BuildBulkMonthlyTimesheetQuery($facility->getId(), 2026, 1, $leadActor));
        self::assertCount(1, $bulkJan->timesheets);
        self::assertSame($staff->id->toString(), $bulkJan->timesheets[0]->staffId);

        // S2-13: Hard-delete of signed staff MUST be blocked!
        /** @var DeleteStaffMemberHandler $deleteHandler */
        $deleteHandler = static::getContainer()->get(DeleteStaffMemberHandler::class);
        try {
            $deleteHandler->handle(new DeleteStaffMemberCommand($facility->getId(), $staff->id));
            self::fail('Expected StaffHasSignedTimesheetsException.');
        } catch (StaffHasSignedTimesheetsException) {
            self::addToAssertionCount(1);
        }

        // S2-13: Editing Jan 2026 cascades timesheet.modified_after_signature to BOTH Jan and signed Feb!
        /** @var UpdateTimesheetRemarksHandler $remarksHandler */
        $remarksHandler = static::getContainer()->get(UpdateTimesheetRemarksHandler::class);
        $remarksHandler->handle(new UpdateTimesheetRemarksCommand($facility->getId(), $staff->id, 2026, 1, ['2026-01-05' => 'Nachtrag'], $leadActor));

        /** @var SecurityAuditLogRepositoryInterface $auditRepo */
        $auditRepo = static::getContainer()->get(SecurityAuditLogRepositoryInterface::class);
        $modEvents = array_values(array_filter(
            $auditRepo->findLatest(50),
            static fn (SecurityAuditLogEntity $e): bool => $e->getAction() === 'timesheet.modified_after_signature',
        ));
        self::assertCount(2, $modEvents);
        $targetIds = array_map(static fn (SecurityAuditLogEntity $e): ?string => $e->getTargetId(), $modEvents);
        self::assertContains($signJan->signature->getId(), $targetIds);
        self::assertContains($signFeb->signature->getId(), $targetIds);
    }

    public function testS213KitaJahrSignedAugDecRemainsValidAfterCreatingNextCalendarYearWorkspace(): void
    {
        $this->setClock('2026-01-15 09:00:00');
        $facility = $this->createFacility('Kita Jahr EES', FacilityType::Kita, 2025);
        $facility->updateSettings(
            name: $facility->getName(),
            type: FacilityType::Kita,
            planningYear: 2025,
            breakCalculationMode: $facility->getBreakCalculationMode(),
            defaultViewDetailLevel: $facility->getDefaultViewDetailLevel(),
            annualSummaryCutoffOverride: new AnnualCutoffDate(7, 31),
            updateAnnualSummaryCutoff: true,
        );
        $this->entityManager->flush();

        $staff = $this->createStaff($facility->getId(), 'Ines Kitajahr', null, '2025-08-01');
        $empUser = $this->createUser('ines.kj@example.test', 'Ines Kitajahr', 'StrongPass123!', UserRole::Mitarbeiter, $facility->getId(), $staff->id);
        $empActor = $empUser;

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $snap2025 = $workspaceRepo->load($facility->getId(), 2025);
        self::assertNotNull($snap2025);
        $w36 = (new WeekScheduleRecord(36, employeeRows: [
            new EmployeeWeekRecord($staff->id, [1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 16, 30))]),
        ]))->markPublished(new \DateTimeImmutable('2025-09-01 08:00:00', new \DateTimeZone('UTC')));
        $workspaceRepo->save($snap2025->withStaffMembers([$staff->withOpeningBalances(0.0, 60, 0.0, 0.0)])->withWeeks([$w36]));

        /** @var SignTimesheetHandler $signHandler */
        $signHandler = static::getContainer()->get(SignTimesheetHandler::class);
        $signHandler->handle(new SignTimesheetCommand($facility->getId(), $staff->id, 2025, 9, $empActor, true, TimesheetSignatureMode::TypedName, 'Ines Kitajahr'));

        // Now create 2026 workspace with DIFFERENT opening balance (simulating fresh 2026 workspace creation)
        $workspaceRepo->save(new WorkspaceSnapshot(
            facilityId: $facility->getId(),
            planningYear: 2026,
            facilityName: $facility->getName(),
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [],
            staffMembers: [$staff->withOpeningBalances(0.0, 0, 0.0, 0.0)],
            weeks: [],
        ));

        /** @var BuildEmployeeTimesheetHandler $tsHandler */
        $tsHandler = static::getContainer()->get(BuildEmployeeTimesheetHandler::class);
        $sep2025 = $tsHandler->handle(new BuildEmployeeTimesheetQuery($facility->getId(), $staff->id, 2025, 9, $empActor));
        self::assertSame(TimesheetSignatureStatus::Valid, $sep2025->signatureSummary?->status);
    }

    public function testS205AndS307FullSecondmentLifecyclePreviewCoverageAutoScheduleConflictsAndCleanup(): void
    {
        $this->setClock('2026-05-01 09:00:00');
        $carrier = $this->createCarrier('Traeger Abordnung');
        $facA = $this->createFacility('Kita Stamm', FacilityType::Kita, 2026, $carrier->getId());
        $facB = $this->createFacility('Kita Ziel', FacilityType::Kita, 2026, $carrier->getId());
        $areaA = $this->createArea($facA->getId(), 'Krippe Stamm');
        $areaB = $this->createArea($facB->getId(), 'Elementar Ziel');

        $staffA = $this->createStaff($facA->getId(), 'Jan Stamm', $areaA, '2026-01-01');
        $staffB = $this->createStaff($facB->getId(), 'Klara Ziel', $areaB, '2026-01-01');

        $adminUser = $this->createUser(
            email: 'carrier.mob@example.test',
            displayName: 'Traeger Admin',
            plainPassword: 'StrongPass123!',
            role: UserRole::Carrier,
            carrierId: $carrier->getId(),
            delegatedPermissions: [Permission::StaffEdit, Permission::ScheduleEdit],
        );
        $adminActor = $adminUser;

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);

        // Configure staffing rule on facB (min 1 specialist 08:00-14:00 Mo-Fr) and facA
        $ruleB = new StaffingRuleRecord(
            id: '019c0000-0000-7000-8000-000000000801',
            name: 'Mindestbesetzung',
            areaId: null,
            weekdays: [1, 2, 3, 4, 5],
            shiftTypeId: null,
            startHour: 8,
            startMinute: 0,
            endHour: 14,
            endMinute: 0,
            minStaff: 1,
            idealStaff: 1,
            minQualifiedAdults: 1,
            scopeMode: StaffingRuleScopeMode::EachArea,
        );
        $snapB = $workspaceRepo->load($facB->getId(), 2026);
        self::assertNotNull($snapB);
        $workspaceRepo->save($snapB->withAutomationConfig(new AutomationConfigRecord(staffingRules: [$ruleB])));

        // S3-07.4: Existing planned shift in source facility on 2026-05-12 blocks secondment creation
        $snapA = $workspaceRepo->load($facA->getId(), 2026);
        self::assertNotNull($snapA);
        $workspaceRepo->save($snapA->withWeeks([
            new WeekScheduleRecord(20, employeeRows: [
                new EmployeeWeekRecord($staffA->id, [2 => new DayEntryRecord(2, new ShiftBlockRecord(8, 0, 16, 0))]),
            ]),
        ]));

        /** @var CreateStaffSecondmentHandler $createSecHandler */
        $createSecHandler = static::getContainer()->get(CreateStaffSecondmentHandler::class);
        try {
            $createSecHandler->handle(new CreateStaffSecondmentCommand($adminActor, $facA->getId(), $staffA->id, $facB->getId(), $areaB, '2026-05-11', '2026-05-15'));
            self::fail('Expected conflict exception for existing source planned shift.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('12.05.2026', $e->getMessage());
        }

        // Clear source shift and create secondment for KW 20 (2026-05-11 .. 2026-05-15)
        $workspaceRepo->save($snapA->withWeeks([])->withAutomationConfig(new AutomationConfigRecord(staffingRules: [$ruleB])));
        $secondment = $createSecHandler->handle(new CreateStaffSecondmentCommand($adminActor, $facA->getId(), $staffA->id, $facB->getId(), $areaB, '2026-05-11', '2026-05-15'));

        // Overlapping secondment rejected
        try {
            $createSecHandler->handle(new CreateStaffSecondmentCommand($adminActor, $facA->getId(), $staffA->id, $facB->getId(), $areaB, '2026-05-13', '2026-05-18'));
            self::fail('Expected overlapping secondment rejection.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('ueberschneidende', $e->getMessage());
        }

        // S3-07.1 & S3-07.2: PreviewWeekScheduleHandler accepts incoming seconded row (no 422!) & counts it in coverage!
        /** @var PreviewWeekScheduleHandler $previewHandler */
        $previewHandler = static::getContainer()->get(PreviewWeekScheduleHandler::class);
        $previewView = $previewHandler->handle(new PreviewWeekScheduleQuery(
            facilityId: $facB->getId(),
            year: 2026,
            weekNumber: 20,
            actor: $adminActor,
            employeeRows: [
                new EmployeeWeekInput($staffA->id, [
                    1 => new DayScheduleInput('08:00', '16:30'),
                ]),
            ],
        ));
        self::assertNotNull($previewView->coverageReport);
        // Monday (day 1) MUST be covered by incoming seconded specialist (not violation!)
        $mondayFinding = null;
        foreach ($previewView->coverageReport->findings as $f) {
            if ($f->dayOfWeek === 1) {
                $mondayFinding = $f;
                break;
            }
        }
        self::assertNotNull($mondayFinding);
        self::assertNotSame(CoverageStatus::Violation, $mondayFinding->status);

        // Persist target shift on Mon 2026-05-11 and test FillRemainingWeekScheduleHandler counts incoming seconded shift!
        $snapBReload = $workspaceRepo->load($facB->getId(), 2026);
        self::assertNotNull($snapBReload);
        $workspaceRepo->save($snapBReload->withWeeks([
            new WeekScheduleRecord(20, employeeRows: [
                new EmployeeWeekRecord($staffA->id, [
                    1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 16, 30)),
                    2 => new DayEntryRecord(2, new ShiftBlockRecord(8, 0, 16, 30)),
                ]),
            ]),
        ]));

        /** @var FillRemainingWeekScheduleHandler $fillHandler */
        $fillHandler = static::getContainer()->get(FillRemainingWeekScheduleHandler::class);
        $fillResult = $fillHandler->handle(new FillRemainingWeekScheduleQuery(
            facilityId: $facB->getId(),
            year: 2026,
            weekNumber: 20,
            actor: $adminActor,
            employeeRows: [
                new EmployeeWeekInput($staffA->id, [
                    1 => new DayScheduleInput('08:00', '16:30'),
                    2 => new DayScheduleInput('08:00', '16:30'),
                ]),
                new EmployeeWeekInput($staffB->id, []),
            ],
        ));
        self::assertNotNull($fillResult->schedule->coverageReport);

        // S3-07.3: GenerateAutoScheduleDraftHandler on source facility NEVER double-books outgoing staff on KW 20!
        $inMemoryDraftStore = new class implements AutoScheduleDraftStoreInterface {
            private ?StoredAutoScheduleDraft $stored = null;

            public function save(StoredAutoScheduleDraft $draft): void
            {
                $this->stored = $draft;
            }

            public function load(FacilityId $facilityId, int $planningYear, string $draftId): ?StoredAutoScheduleDraft
            {
                return $this->stored;
            }

            public function loadLatest(FacilityId $facilityId, int $planningYear): ?StoredAutoScheduleDraft
            {
                return $this->stored;
            }

            public function delete(FacilityId $facilityId, int $planningYear, string $draftId): void
            {
                $this->stored = null;
            }
        };
        /** @var FacilityDirectoryInterface $facDir */
        $facDir = static::getContainer()->get(FacilityDirectoryInterface::class);
        /** @var IdGeneratorInterface $idGen */
        $idGen = static::getContainer()->get(IdGeneratorInterface::class);
        /** @var ClockInterface $clock */
        $clock = static::getContainer()->get(ClockInterface::class);
        /** @var StaffSecondmentLookupInterface $secLookup */
        $secLookup = static::getContainer()->get(StaffSecondmentLookupInterface::class);
        $autoHandler = new GenerateAutoScheduleDraftHandler(
            facilityDirectory: $facDir,
            workspaceRepository: $workspaceRepo,
            draftStore: $inMemoryDraftStore,
            idGenerator: $idGen,
            clock: $clock,
            secondmentLookup: $secLookup,
        );
        $draft = $autoHandler->handle(new GenerateAutoScheduleDraftCommand(
            facilityId: $facA->getId(),
            actor: $adminActor,
            fromWeek: 20,
            toWeek: 20,
            conflictMode: ApplyConflictMode::PreserveAbsencesAndExisting,
        ));
        foreach ($draft->weeks[0]->employeeRows as $row) {
            if ($row->staffId->equals($staffA->id)) {
                foreach ($row->days as $dayEntry) {
                    self::assertSame([], $dayEntry->allPlannedBlocks(), 'Outgoing seconded staff must not be scheduled by AutoSchedule.');
                }
            }
        }

        // S3-07.5: Shorten secondment to 2026-05-11 -> clears future shift on 2026-05-12 in target facility!
        /** @var CancelStaffSecondmentHandler $cancelSecHandler */
        $cancelSecHandler = static::getContainer()->get(CancelStaffSecondmentHandler::class);
        $cancelSecHandler->handle(new CancelStaffSecondmentCommand($adminActor, $secondment->id, '2026-05-11'));
        $snapBAfterShorten = $workspaceRepo->load($facB->getId(), 2026);
        self::assertNotNull($snapBAfterShorten);
        $rowAfterShorten = $snapBAfterShorten->weeks[0]->employeeRows[0] ?? null;
        self::assertNotNull($rowAfterShorten);
        self::assertNotNull($rowAfterShorten->days[1]->block1 ?? null);
        self::assertArrayNotHasKey(2, $rowAfterShorten->days);

        // Advance clock past 2026-05-11 -> retroactive full cancel of worked past shift MUST be blocked!
        $this->setClock('2026-05-13 09:00:00');
        try {
            $cancelSecHandler->handle(new CancelStaffSecondmentCommand($adminActor, $secondment->id, null));
            self::fail('Expected block on retroactive cancellation of past target shift.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('11.05.2026', $e->getMessage());
        }
    }

    public function testS206AndS311PermanentTransferLeaveMathFutureYearCleanupUniqueAndRelink(): void
    {
        $this->setClock('2026-06-01 09:00:00');
        $carrier = $this->createCarrier('Traeger Versetzung');
        $facA = $this->createFacility('Kita Alt', FacilityType::Kita, 2026, $carrier->getId());
        $facB = $this->createFacility('Kita Neu', FacilityType::Kita, 2026, $carrier->getId());
        $areaA = $this->createArea($facA->getId(), 'Krippe Alt');
        $areaB = $this->createArea($facB->getId(), 'Elementar Neu');

        $staffA = $this->createStaff($facA->getId(), 'Lukas Transfer', $areaA, '2026-01-01');
        $partnerA = $this->createStaff($facA->getId(), 'Mona Partner', $areaA, '2026-01-01');

        $adminUser = $this->createUser(
            email: 'carrier.tr@example.test',
            displayName: 'Traeger Leitung',
            plainPassword: 'StrongPass123!',
            role: UserRole::Carrier,
            carrierId: $carrier->getId(),
            delegatedPermissions: [Permission::StaffEdit],
        );
        $empUser = $this->createUser('lukas.tr@example.test', 'Lukas Transfer', 'StrongPass123!', UserRole::Mitarbeiter, $facA->getId(), $staffA->id);
        $adminActor = $adminUser;

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        // Pre-create future target year 2027 (with an existing staff member, as after year rollover) to test propagation!
        $existingTargetStaff2027 = new StaffMemberRecord(
            id: StaffId::fromString('019c0000-0000-7000-8000-000000000909'),
            displayName: 'Bestand 2027',
            personnelNumber: null,
            areaId: $areaB,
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
        );
        $workspaceRepo->save(new WorkspaceSnapshot(
            facilityId: $facB->getId(),
            planningYear: 2027,
            facilityName: $facB->getName(),
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [],
            staffMembers: [$existingTargetStaff2027],
            weeks: [],
        ));

        // Create open future requests in source facility (absence, time correction, remote work, shift change)
        /** @var AbsenceRequestRepositoryInterface $absRepo */
        $absRepo = static::getContainer()->get(AbsenceRequestRepositoryInterface::class);
        $futureAbs = new AbsenceRequestEntity(
            id: '019c0000-0000-7000-8000-000000000901',
            facilityId: $facA->getId(),
            staffId: $staffA->id,
            requestedByUserId: $empUser->getId(),
            type: AbsenceRequestType::Urlaub,
            startDate: new \DateTimeImmutable('2026-08-10', new \DateTimeZone('UTC')),
            endDate: new \DateTimeImmutable('2026-08-14', new \DateTimeZone('UTC')),
            employeeNote: 'Sommerurlaub',
            createdAt: new \DateTimeImmutable('2026-05-01 08:00:00', new \DateTimeZone('UTC')),
        );
        $absRepo->save($futureAbs);

        /** @var TimeCorrectionRequestRepositoryInterface $tcRepo */
        $tcRepo = static::getContainer()->get(TimeCorrectionRequestRepositoryInterface::class);
        $futureTc = new TimeCorrectionRequestEntity(
            id: '019c0000-0000-7000-8000-000000000902',
            facilityId: $facA->getId(),
            staffId: $staffA->id,
            requestedByUserId: $empUser->getId(),
            workDate: new \DateTimeImmutable('2026-07-05', new \DateTimeZone('UTC')),
            proposedStartHour: 8,
            proposedStartMinute: 0,
            proposedEndHour: 16,
            proposedEndMinute: 0,
            proposedBreakMinutes: 30,
            reason: 'Vergessen',
            createdAt: new \DateTimeImmutable('2026-05-01 08:00:00', new \DateTimeZone('UTC')),
        );
        $tcRepo->save($futureTc);

        /** @var RemoteWorkRequestRepositoryInterface $rwRepo */
        $rwRepo = static::getContainer()->get(RemoteWorkRequestRepositoryInterface::class);
        $openRw = new RemoteWorkAuthorizationRequestEntity(
            id: '019c0000-0000-7000-8000-000000000903',
            facilityId: $facA->getId(),
            staffId: $staffA->id,
            requestedByUserId: $empUser->getId(),
            reason: 'Homeoffice',
            createdAt: new \DateTimeImmutable('2026-05-01 08:00:00', new \DateTimeZone('UTC')),
        );
        $rwRepo->save($openRw);

        /** @var ShiftChangeProposalRepositoryInterface $scRepo */
        $scRepo = static::getContainer()->get(ShiftChangeProposalRepositoryInterface::class);
        $openSc = new ShiftChangeProposalEntity(
            id: '019c0000-0000-7000-8000-000000000904',
            facilityId: $facA->getId(),
            workDate: new \DateTimeImmutable('2026-07-10', new \DateTimeZone('UTC')),
            type: ShiftChangeProposalType::ShiftSwap,
            initialStatus: ShiftChangeProposalStatus::PendingPartner,
            initiatorStaffId: $staffA->id,
            initiatorUserId: $empUser->getId(),
            partnerStaffId: $partnerA->id,
            initiatorOriginalSummary: '08:00-16:00',
            initiatorProposedBlock1: new ShiftBlockRecord(9, 0, 17, 0),
            initiatorProposedBlock2: null,
            partnerOriginalSummary: '09:00-17:00',
            partnerProposedBlock1: new ShiftBlockRecord(8, 0, 16, 0),
            partnerProposedBlock2: null,
            reason: 'Tausch',
            coverageWarningSummary: null,
            createdAt: new \DateTimeImmutable('2026-05-01 08:00:00', new \DateTimeZone('UTC')),
        );
        $scRepo->save($openSc);
        $scRepo->flush();

        // Execute future permanent transfer effective 2026-07-01 with 15.0 remaining leave
        /** @var TransferStaffMemberHandler $transferHandler */
        $transferHandler = static::getContainer()->get(TransferStaffMemberHandler::class);
        $transferResult = $transferHandler->handle(new TransferStaffMemberCommand(
            actor: $adminActor,
            sourceFacilityId: $facA->getId(),
            sourceStaffId: $staffA->id,
            targetFacilityId: $facB->getId(),
            targetAreaId: $areaB,
            effectiveDateIso: '2026-07-01',
            carryoverLeaveDays: 15.0,
            overtimeCarryoverMinutes: 60,
            azvDays: 1.0,
            regenerationDays: 1.0,
        ));

        // S2-06: NO double-grant of annualLeaveDays + additionalLeaveDays in effective year 2026!
        self::assertSame(0.0, $transferResult->successorStaff->annualLeaveDays);
        self::assertSame(0.0, $transferResult->successorStaff->additionalLeaveDays);
        self::assertSame(15.0, $transferResult->successorStaff->carryoverLeaveDays);

        // S2-06: Propagated into already-created 2027 with fresh full annual entitlement (30.0)!
        $snapB2027 = $workspaceRepo->load($facB->getId(), 2027);
        self::assertNotNull($snapB2027);
        self::assertCount(2, $snapB2027->staffMembers);
        $propagated2027 = null;
        foreach ($snapB2027->staffMembers as $member2027) {
            if ($member2027->id->equals($transferResult->successorStaff->id)) {
                $propagated2027 = $member2027;
                break;
            }
        }
        self::assertNotNull($propagated2027);
        self::assertSame(30.0, $propagated2027->annualLeaveDays);
        self::assertSame(0.0, $propagated2027->carryoverLeaveDays);

        // S3-11: All 4 open future source requests cancelled/rejected!
        $this->entityManager->clear();
        self::assertSame(AbsenceRequestStatus::Cancelled, $absRepo->findById($futureAbs->getId())?->getStatus());
        self::assertSame(TimeCorrectionRequestStatus::Rejected, $tcRepo->findById($futureTc->getId())?->getStatus());
        self::assertSame(RemoteWorkRequestStatus::Rejected, $rwRepo->findById($openRw->getId())?->getStatus());
        self::assertSame(ShiftChangeProposalStatus::Cancelled, $scRepo->findById($facA->getId(), $openSc->getId())?->getStatus());

        // S3-11: Duplicate transfer for same source_staff_id rejected!
        try {
            $transferHandler->handle(new TransferStaffMemberCommand(
                actor: $adminActor,
                sourceFacilityId: $facA->getId(),
                sourceStaffId: $staffA->id,
                targetFacilityId: $facB->getId(),
                targetAreaId: $areaB,
                effectiveDateIso: '2026-07-01',
            ));
            self::fail('Expected duplicate transfer rejection.');
        } catch (\InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        // S3-11: Deferred relink runs transactionally on 2026-07-01 and is idempotent
        /** @var ApplyDueStaffTransferRelinksHandler $relinkHandler */
        $relinkHandler = static::getContainer()->get(ApplyDueStaffTransferRelinksHandler::class);
        $relinkedCount = $relinkHandler->processDueRelinks(new \DateTimeImmutable('2026-07-01 06:00:00', new \DateTimeZone('UTC')));
        self::assertSame(1, $relinkedCount);
        self::assertSame(0, $relinkHandler->processDueRelinks(new \DateTimeImmutable('2026-07-01 07:00:00', new \DateTimeZone('UTC'))));

        $this->entityManager->clear();
        /** @var UserRepositoryInterface $userRepo */
        $userRepo = static::getContainer()->get(UserRepositoryInterface::class);
        $reloadedEmp = $userRepo->findByEmail('lukas.tr@example.test');
        self::assertNotNull($reloadedEmp);
        self::assertSame($facB->getIdString(), $reloadedEmp->getFacilityIdString());
        self::assertSame($transferResult->successorStaff->id->toString(), $reloadedEmp->getLinkedStaffIdString());

        /** @var StaffTransferRepositoryInterface $transferRepo */
        $transferRepo = static::getContainer()->get(StaffTransferRepositoryInterface::class);
        self::assertNotNull($transferRepo->findByIdForUpdate($transferResult->transfer->id));
    }

    public function testS301AndS208DatabaseModeRolloverPreservesAutomationConfigAndAdditiveAzvRt(): void
    {
        $this->setClock('2026-12-15 09:00:00');
        $facility = $this->createFacility('Kita DB Rollover', FacilityType::Kita, 2026);
        $staff = $this->createStaff($facility->getId(), 'Nora DB', null, '2026-01-01');
        $leadUser = $this->createUser('lead.dbroll@example.test', 'Leitung DB', 'StrongPass123!', UserRole::Leitung, $facility->getId());
        $leadActor = $leadUser;

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $snap2026 = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($snap2026);

        $rule = new StaffingRuleRecord(
            id: '019c0000-0000-7000-8000-000000000950',
            name: 'Basisbesetzung',
            areaId: null,
            weekdays: [1, 2, 3, 4, 5],
            shiftTypeId: null,
            startHour: 8,
            startMinute: 0,
            endHour: 14,
            endMinute: 0,
            minStaff: 1,
            idealStaff: 2,
            minQualifiedAdults: 1,
            scopeMode: StaffingRuleScopeMode::Facility,
        );
        $staffWithAzvRt = $staff->withOpeningBalances(0.0, 0, 2.0, 2.0);
        // KW 2 2026 (2026-01-05 .. 2026-01-09) lies fully on/after entryDate 2026-01-01
        $week2 = (new WeekScheduleRecord(2, employeeRows: [
            new EmployeeWeekRecord($staff->id, [
                1 => new DayEntryRecord(1, dayNote: 'AZV'),
                2 => new DayEntryRecord(2, dayNote: 'RT'),
            ]),
        ]))->markPublished(new \DateTimeImmutable('2026-01-01 08:00:00', new \DateTimeZone('UTC')));

        $workspaceRepo->save(
            $snap2026
                ->withStaffMembers([$staffWithAzvRt])
                ->withWeeks([$week2])
                ->withAutomationConfig(new AutomationConfigRecord(staffingRules: [$rule])),
        );

        /** @var ExecuteYearRolloverHandler $execHandler */
        $execHandler = static::getContainer()->get(ExecuteYearRolloverHandler::class);
        $res = $execHandler->handle(new ExecuteYearRolloverCommand(
            facilityId: $facility->getId(),
            sourceYear: 2026,
            options: new YearRolloverOptions(carryOverAzv: true, carryOverRegeneration: true),
            actor: $leadActor,
        ));

        self::assertNotNull($res->targetSnapshot->automationConfig);
        self::assertCount(1, $res->targetSnapshot->automationConfig->staffingRules);
        self::assertSame('Basisbesetzung', $res->targetSnapshot->automationConfig->staffingRules[0]->name);
        self::assertSame(3.0, $res->targetSnapshot->staffMembers[0]->azvDays);
        self::assertSame(3.0, $res->targetSnapshot->staffMembers[0]->regenerationDays);
    }

    private function createArea(FacilityId $facilityId, string $name): AreaId
    {
        /** @var CreateAreaHandler $handler */
        $handler = static::getContainer()->get(CreateAreaHandler::class);

        return $handler->handle(new CreateAreaCommand($facilityId, $name))->getId();
    }

    private function createStaff(FacilityId $facilityId, string $name, ?AreaId $areaId, ?string $entryDate = null): StaffMemberRecord
    {
        /** @var CreateStaffMemberHandler $handler */
        $handler = static::getContainer()->get(CreateStaffMemberHandler::class);

        return $handler->handle(new CreateStaffMemberCommand(
            facilityId: $facilityId,
            displayName: $name,
            personnelNumber: null,
            areaId: $areaId,
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 40.0,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 0.0,
            overtimeCarryoverMinutes: 0,
            azvDays: 2.0,
            regenerationDays: 2.0,
            isActive: true,
            entryDate: $entryDate,
        ));
    }

    private function setClock(string $dateTime): void
    {
        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $clock->setNow(new \DateTimeImmutable($dateTime, new \DateTimeZone('Europe/Berlin')));
    }
}
