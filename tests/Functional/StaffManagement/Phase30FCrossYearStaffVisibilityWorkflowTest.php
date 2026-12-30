<?php

declare(strict_types=1);

namespace App\Tests\Functional\StaffManagement;

use App\Contracts\Facility\FacilityType;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ScopedWorkspaceWriterInterface;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Facility\Application\UpdateFacilitySettings\UpdateFacilitySettingsCommand;
use App\Facility\Application\UpdateFacilitySettings\UpdateFacilitySettingsHandler;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\ShiftPlanning\Application\LoadWeekSchedule\LoadWeekScheduleHandler;
use App\ShiftPlanning\Application\LoadWeekSchedule\LoadWeekScheduleQuery;
use App\ShiftPlanning\Application\View\EmployeeWeekView;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberCommand;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberHandler;
use App\StaffManagement\Application\UpdateStaffMember\UpdateStaffMemberCommand;
use App\StaffManagement\Application\UpdateStaffMember\UpdateStaffMemberHandler;
use App\Tests\Functional\DatabaseWebTestCase;

final class Phase30FCrossYearStaffVisibilityWorkflowTest extends DatabaseWebTestCase
{
    public function testForwardCrossYearCreateVisibleInKw53BothOn2027AndAfterSwitchingBackTo2026(): void
    {
        $facility = $this->createFacility('Kita Phase 30F Forward', FacilityType::Kita, 2026);
        $leitung = $this->createUser(
            email: 'leitung-30f-forward@example.test',
            displayName: 'Leitung 30F Forward',
            plainPassword: 'Phase30FPassword!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );

        /** @var CreateStaffMemberHandler $createStaff */
        $createStaff = static::getContainer()->get(CreateStaffMemberHandler::class);
        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        /** @var ScopedWorkspaceWriterInterface $scopedWriter */
        $scopedWriter = static::getContainer()->get(ScopedWorkspaceWriterInterface::class);

        $alpha = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Alpha Bestand',
            weeklyWorkDays: 5,
            weeklyHours: 39.0,
        ));

        // Persist a real shift for Alpha in 2026-W53 to ensure cross-year sync never touches week rows
        $scopedWriter->saveWeek(
            facilityId: $facility->getId(),
            planningYear: 2026,
            week: new WeekScheduleRecord(
                weekNumber: 53,
                facilityDayNotices: [],
                employeeRows: [
                    new EmployeeWeekRecord(
                        staffId: $alpha->id,
                        days: [
                            2 => new DayEntryRecord(
                                dayOfWeek: 2,
                                block1: new ShiftBlockRecord(8, 0, 16, 0),
                            ),
                        ],
                    ),
                ],
            ),
        );

        // Create persisted 2027 workspace and switch facility.planningYear to 2027
        $snap2026Before = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($snap2026Before);
        $scopedWriter->saveWeekWithRosterFallback(
            facilityId: $facility->getId(),
            planningYear: 2027,
            week: new WeekScheduleRecord(weekNumber: 1, facilityDayNotices: [], employeeRows: []),
            shouldPersistWeek: true,
            fallbackStaffMembers: [$alpha],
            fallbackAutomationConfig: $snap2026Before->automationConfig,
        );
        $this->switchPlanningYear($facility->getId(), $facility->getName(), 2027);

        // Create Beta KW53 while planningYear = 2027 with entryDate = 2026-12-29 (Tue of 2026-W53)
        $beta = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Beta KW53',
            weeklyWorkDays: 5,
            weeklyHours: 39.0,
            entryDate: '2026-12-29',
        ));

        // Same StaffId in both 2026 and 2027, zero duplicates, Alpha's 2026-W53 shift preserved
        $snap2026 = $workspaceRepo->load($facility->getId(), 2026);
        $snap2027 = $workspaceRepo->load($facility->getId(), 2027);
        self::assertNotNull($snap2026);
        self::assertNotNull($snap2027);
        self::assertSame(1, $this->countStaffIdOccurrences($snap2026->staffMembers, $beta->id));
        self::assertSame(1, $this->countStaffIdOccurrences($snap2027->staffMembers, $beta->id));
        $this->assertAlphaWeek53ShiftPreserved($snap2026->weeks, $alpha->id);

        // Step 2: While STILL on planningYear = 2027, KW 53/2026 shows Beta with Mon locked and Tue-Sun active
        /** @var LoadWeekScheduleHandler $loadWeek */
        $loadWeek = static::getContainer()->get(LoadWeekScheduleHandler::class);
        $weekView2027 = $loadWeek->handle(new LoadWeekScheduleQuery(
            facilityId: $facility->getId(),
            year: 2026,
            weekNumber: 53,
            actor: $leitung,
        ));
        $betaRowOn2027 = $this->findWeekRowByStaffId($weekView2027->rows, $beta->id);
        self::assertNotNull($betaRowOn2027);
        self::assertTrue($betaRowOn2027->days[1]->isInactiveDay);
        self::assertSame('Vor Eintritt', $betaRowOn2027->days[1]->inactiveReason);
        for ($d = 2; $d <= 7; ++$d) {
            self::assertFalse($betaRowOn2027->days[$d]->isInactiveDay, sprintf('Day %d must be active on planningYear=2027.', $d));
        }

        // Step 3: Switch facility back to planningYear = 2026
        $this->switchPlanningYear($facility->getId(), $facility->getName(), 2026);

        $this->client->loginUser($leitung);
        $this->client->request('GET', sprintf('/facilities/%s/staff', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Beta KW53');

        $this->client->request('GET', sprintf('/facilities/%s/staff/%s/edit', $facility->getIdString(), $beta->id->toString()));
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Beta KW53', (string) $this->client->getResponse()->getContent());

        $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/53', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Beta KW53');

        $weekView2026 = $loadWeek->handle(new LoadWeekScheduleQuery(
            facilityId: $facility->getId(),
            year: 2026,
            weekNumber: 53,
            actor: $leitung,
        ));
        $betaRowOn2026 = $this->findWeekRowByStaffId($weekView2026->rows, $beta->id);
        self::assertNotNull($betaRowOn2026);
        self::assertTrue($betaRowOn2026->days[1]->isInactiveDay);
        self::assertSame('Vor Eintritt', $betaRowOn2026->days[1]->inactiveReason);
        for ($d = 2; $d <= 7; ++$d) {
            self::assertFalse($betaRowOn2026->days[$d]->isInactiveDay, sprintf('Day %d must be active after switching back to 2026.', $d));
        }
    }

    public function testReverseCrossYearCreateAndRetroactiveEntryDateEdit(): void
    {
        $facility = $this->createFacility('Kita Phase 30F Reverse', FacilityType::Kita, 2026);
        $leitung = $this->createUser(
            email: 'leitung-30f-reverse@example.test',
            displayName: 'Leitung 30F Reverse',
            plainPassword: 'Phase30FPassword!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );

        /** @var CreateStaffMemberHandler $createStaff */
        $createStaff = static::getContainer()->get(CreateStaffMemberHandler::class);
        /** @var UpdateStaffMemberHandler $updateStaff */
        $updateStaff = static::getContainer()->get(UpdateStaffMemberHandler::class);
        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        /** @var ScopedWorkspaceWriterInterface $scopedWriter */
        $scopedWriter = static::getContainer()->get(ScopedWorkspaceWriterInterface::class);

        $alpha = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Alpha Bestand',
            weeklyWorkDays: 5,
            weeklyHours: 39.0,
        ));
        $scopedWriter->saveWeek(
            facilityId: $facility->getId(),
            planningYear: 2026,
            week: new WeekScheduleRecord(
                weekNumber: 53,
                facilityDayNotices: [],
                employeeRows: [
                    new EmployeeWeekRecord(
                        staffId: $alpha->id,
                        days: [
                            2 => new DayEntryRecord(
                                dayOfWeek: 2,
                                block1: new ShiftBlockRecord(8, 0, 16, 0),
                            ),
                        ],
                    ),
                ],
            ),
        );

        $snap2026Initial = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($snap2026Initial);
        $scopedWriter->saveWeekWithRosterFallback(
            facilityId: $facility->getId(),
            planningYear: 2027,
            week: new WeekScheduleRecord(weekNumber: 1, facilityDayNotices: [], employeeRows: []),
            shouldPersistWeek: true,
            fallbackStaffMembers: [$alpha],
            fallbackAutomationConfig: $snap2026Initial->automationConfig,
        );

        // 2026 active, 2027 already exists -> create Gamma (2027-01-02) and Delta (2027-02-01)
        $gamma = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Gamma Neujahr',
            weeklyWorkDays: 5,
            weeklyHours: 39.0,
            entryDate: '2027-01-02',
        ));
        $delta = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Delta Februar',
            weeklyWorkDays: 5,
            weeklyHours: 39.0,
            entryDate: '2027-02-01',
        ));

        $snap2026 = $workspaceRepo->load($facility->getId(), 2026);
        $snap2027 = $workspaceRepo->load($facility->getId(), 2027);
        self::assertNotNull($snap2026);
        self::assertNotNull($snap2027);
        self::assertSame(1, $this->countStaffIdOccurrences($snap2026->staffMembers, $gamma->id));
        self::assertSame(1, $this->countStaffIdOccurrences($snap2027->staffMembers, $gamma->id));
        self::assertSame(1, $this->countStaffIdOccurrences($snap2026->staffMembers, $delta->id));
        self::assertSame(1, $this->countStaffIdOccurrences($snap2027->staffMembers, $delta->id));

        /** @var LoadWeekScheduleHandler $loadWeek */
        $loadWeek = static::getContainer()->get(LoadWeekScheduleHandler::class);
        $week53 = $loadWeek->handle(new LoadWeekScheduleQuery(
            facilityId: $facility->getId(),
            year: 2026,
            weekNumber: 53,
            actor: $leitung,
        ));
        $gammaRow = $this->findWeekRowByStaffId($week53->rows, $gamma->id);
        self::assertNotNull($gammaRow);
        for ($d = 1; $d <= 5; ++$d) {
            self::assertTrue($gammaRow->days[$d]->isInactiveDay);
            self::assertSame('Vor Eintritt', $gammaRow->days[$d]->inactiveReason);
        }
        for ($d = 6; $d <= 7; ++$d) {
            self::assertFalse($gammaRow->days[$d]->isInactiveDay);
        }

        // Switch to 2027: Gamma and Delta are visible on /staff; create Epsilon (2027-02-01) -> NOT in 2026
        $this->switchPlanningYear($facility->getId(), $facility->getName(), 2027);
        $this->client->loginUser($leitung);
        $this->client->request('GET', sprintf('/facilities/%s/staff', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Gamma Neujahr');
        self::assertSelectorTextContains('body', 'Delta Februar');

        $epsilon = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Epsilon Spaet',
            weeklyWorkDays: 5,
            weeklyHours: 39.0,
            entryDate: '2027-02-01',
        ));
        $snap2026BeforeEdit = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($snap2026BeforeEdit);
        self::assertSame(0, $this->countStaffIdOccurrences($snap2026BeforeEdit->staffMembers, $epsilon->id));

        // Retroactively edit Epsilon entryDate back into 2026-W53 (2026-12-29)
        $updateStaff->handle(new UpdateStaffMemberCommand(
            facilityId: $facility->getId(),
            staffId: $epsilon->id,
            displayName: 'Epsilon Spaet',
            personnelNumber: null,
            areaId: null,
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 39.0,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 4.0,
            overtimeCarryoverMinutes: 180,
            azvDays: 0.0,
            regenerationDays: 0.0,
            isActive: true,
            entryDate: '2026-12-29',
        ));

        $snap2026AfterEdit = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($snap2026AfterEdit);
        self::assertSame(1, $this->countStaffIdOccurrences($snap2026AfterEdit->staffMembers, $epsilon->id));
        $this->assertAlphaWeek53ShiftPreserved($snap2026AfterEdit->weeks, $alpha->id);

        // Give 2026 year-specific carryovers, then edit entryDate again -> no duplicate & carryovers preserved
        $customized2026Staff = [];
        foreach ($snap2026AfterEdit->staffMembers as $member) {
            $customized2026Staff[] = $member->id->equals($epsilon->id)
                ? $member->withOpeningBalances(carryoverLeaveDays: 2.5, overtimeCarryoverMinutes: -60, azvDays: 1.0, regenerationDays: 0.5)
                : $member;
        }
        $scopedWriter->saveStaffMembers($facility->getId(), 2026, $customized2026Staff);

        $updateStaff->handle(new UpdateStaffMemberCommand(
            facilityId: $facility->getId(),
            staffId: $epsilon->id,
            displayName: 'Epsilon Spaet',
            personnelNumber: null,
            areaId: null,
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 39.0,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 9.0,
            overtimeCarryoverMinutes: 600,
            azvDays: 3.0,
            regenerationDays: 2.0,
            isActive: true,
            entryDate: '2026-12-30',
        ));

        $snap2026Final = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($snap2026Final);
        self::assertSame(1, $this->countStaffIdOccurrences($snap2026Final->staffMembers, $epsilon->id));
        $epsilon2026 = null;
        foreach ($snap2026Final->staffMembers as $member) {
            if ($member->id->equals($epsilon->id)) {
                $epsilon2026 = $member;
                break;
            }
        }
        self::assertNotNull($epsilon2026);
        self::assertSame('2026-12-30', $epsilon2026->entryDate);
        self::assertSame(2.5, $epsilon2026->carryoverLeaveDays);
        self::assertSame(-60, $epsilon2026->overtimeCarryoverMinutes);
        self::assertSame(1.0, $epsilon2026->azvDays);
        self::assertSame(0.5, $epsilon2026->regenerationDays);
        $this->assertAlphaWeek53ShiftPreserved($snap2026Final->weeks, $alpha->id);
    }

    public function testEarlyExitDoesNotLeakAndMidWeekExitSyncsWithoutDeletingRows(): void
    {
        $facility = $this->createFacility('Kita Phase 30F Exit', FacilityType::Kita, 2026);
        $leitung = $this->createUser(
            email: 'leitung-30f-exit@example.test',
            displayName: 'Leitung 30F Exit',
            plainPassword: 'Phase30FPassword!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );

        /** @var CreateStaffMemberHandler $createStaff */
        $createStaff = static::getContainer()->get(CreateStaffMemberHandler::class);
        /** @var UpdateStaffMemberHandler $updateStaff */
        $updateStaff = static::getContainer()->get(UpdateStaffMemberHandler::class);
        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        /** @var ScopedWorkspaceWriterInterface $scopedWriter */
        $scopedWriter = static::getContainer()->get(ScopedWorkspaceWriterInterface::class);

        $alpha = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Alpha Bestand',
            weeklyWorkDays: 5,
            weeklyHours: 39.0,
        ));
        $snap2026Initial = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($snap2026Initial);
        $scopedWriter->saveWeekWithRosterFallback(
            facilityId: $facility->getId(),
            planningYear: 2027,
            week: new WeekScheduleRecord(weekNumber: 1, facilityDayNotices: [], employeeRows: []),
            shouldPersistWeek: true,
            fallbackStaffMembers: [$alpha],
            fallbackAutomationConfig: $snap2026Initial->automationConfig,
        );

        // Creating a staff member in 2026 with exitDate = 2025-12-20 must NOT leak into 2027
        $earlyExit = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Frueh Ausgetreten',
            weeklyWorkDays: 5,
            weeklyHours: 39.0,
            entryDate: '2025-01-01',
            exitDate: '2025-12-20',
        ));
        $snap2027 = $workspaceRepo->load($facility->getId(), 2027);
        self::assertNotNull($snap2027);
        self::assertSame(0, $this->countStaffIdOccurrences($snap2027->staffMembers, $earlyExit->id));

        // Creating a staff member in 2027 with exitDate = 2026-12-30 syncs into 2026 (KW 53 Mon-Wed active, Thu-Sun locked)
        $this->switchPlanningYear($facility->getId(), $facility->getName(), 2027);
        $midExit = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Austritt KW53',
            weeklyWorkDays: 5,
            weeklyHours: 39.0,
            entryDate: '2026-01-01',
            exitDate: '2026-12-30',
        ));

        $this->switchPlanningYear($facility->getId(), $facility->getName(), 2026);
        $snap2026 = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($snap2026);
        self::assertSame(1, $this->countStaffIdOccurrences($snap2026->staffMembers, $midExit->id));

        /** @var LoadWeekScheduleHandler $loadWeek */
        $loadWeek = static::getContainer()->get(LoadWeekScheduleHandler::class);
        $week53 = $loadWeek->handle(new LoadWeekScheduleQuery(
            facilityId: $facility->getId(),
            year: 2026,
            weekNumber: 53,
            actor: $leitung,
        ));
        $midExitRow = $this->findWeekRowByStaffId($week53->rows, $midExit->id);
        self::assertNotNull($midExitRow);
        for ($d = 1; $d <= 3; ++$d) {
            self::assertFalse($midExitRow->days[$d]->isInactiveDay);
        }
        for ($d = 4; $d <= 7; ++$d) {
            self::assertTrue($midExitRow->days[$d]->isInactiveDay);
            self::assertSame('Nach Austritt', $midExitRow->days[$d]->inactiveReason);
        }

        // Moving dual-year Alpha's exitDate to 2026-12-30 syncs exitDate to 2027 without deleting row
        $updateStaff->handle(new UpdateStaffMemberCommand(
            facilityId: $facility->getId(),
            staffId: $alpha->id,
            displayName: 'Alpha Bestand',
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
            isActive: true,
            entryDate: '2026-01-01',
            exitDate: '2026-12-30',
        ));
        $snap2027After = $workspaceRepo->load($facility->getId(), 2027);
        self::assertNotNull($snap2027After);
        self::assertSame(1, $this->countStaffIdOccurrences($snap2027After->staffMembers, $alpha->id));
        $alpha2027 = null;
        foreach ($snap2027After->staffMembers as $member) {
            if ($member->id->equals($alpha->id)) {
                $alpha2027 = $member;
                break;
            }
        }
        self::assertNotNull($alpha2027);
        self::assertSame('2026-12-30', $alpha2027->exitDate);
    }

    private function switchPlanningYear(FacilityId $facilityId, string $facilityName, int $targetYear): void
    {
        /** @var UpdateFacilitySettingsHandler $updateSettings */
        $updateSettings = static::getContainer()->get(UpdateFacilitySettingsHandler::class);
        $updateSettings->handle(new UpdateFacilitySettingsCommand(
            facilityId: $facilityId,
            name: $facilityName,
            type: FacilityType::Kita,
            planningYear: $targetYear,
            breakCalculationMode: 'minute_exact',
            defaultViewDetailLevel: 3,
        ));
    }

    /**
     * @param list<StaffMemberRecord> $staffMembers
     */
    private function countStaffIdOccurrences(array $staffMembers, StaffId $staffId): int
    {
        $count = 0;
        foreach ($staffMembers as $member) {
            if ($member->id->equals($staffId)) {
                ++$count;
            }
        }

        return $count;
    }

    /**
     * @param list<EmployeeWeekView> $rows
     */
    private function findWeekRowByStaffId(array $rows, StaffId $staffId): ?EmployeeWeekView
    {
        foreach ($rows as $row) {
            if ($row->staffId === $staffId->toString()) {
                return $row;
            }
        }

        return null;
    }

    /**
     * @param list<WeekScheduleRecord> $weeks
     */
    private function assertAlphaWeek53ShiftPreserved(array $weeks, StaffId $alphaId): void
    {
        foreach ($weeks as $week) {
            if ($week->weekNumber !== 53) {
                continue;
            }
            foreach ($week->employeeRows as $row) {
                if ($row->staffId->equals($alphaId) && isset($row->days[2]) && $row->days[2]->block1 !== null) {
                    self::assertSame(8, $row->days[2]->block1->startHour);
                    self::assertSame(16, $row->days[2]->block1->endHour);

                    return;
                }
            }
        }

        self::fail('Expected Alpha Bestand saved shift in 2026-W53 day 2 to remain untouched.');
    }
}
