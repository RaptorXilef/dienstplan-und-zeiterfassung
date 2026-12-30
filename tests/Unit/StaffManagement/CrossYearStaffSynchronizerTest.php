<?php

declare(strict_types=1);

namespace App\Tests\Unit\StaffManagement;

use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityAreaSummary;
use App\Contracts\Facility\FacilitySummary;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Workspace\AutomationConfigRecord;
use App\Contracts\Workspace\MultiYearWorkspaceCatalogInterface;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ScopedWorkspaceWriterInterface;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\SharedKernel\Domain\AnnualCutoffDate;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\StaffManagement\Application\Support\CrossYearStaffSynchronizer;
use PHPUnit\Framework\TestCase;

final class CrossYearStaffSynchronizerTest extends TestCase
{
    public function testIsoYearExtendedBoundsCaptureOverhangWeeks(): void
    {
        self::assertSame(['2025-12-29', '2027-01-03'], CrossYearStaffSynchronizer::isoYearExtendedBounds(2026));
        self::assertSame(['2027-01-01', '2028-01-02'], CrossYearStaffSynchronizer::isoYearExtendedBounds(2027));
    }

    public function testOverlapsYearRespectsIsoWeekBoundaries(): void
    {
        $entry20261229 = $this->makeStaff('a1', 'Entry 2026-12-29', entryDate: '2026-12-29');
        self::assertTrue(CrossYearStaffSynchronizer::overlapsYear($entry20261229, 2026));
        self::assertTrue(CrossYearStaffSynchronizer::overlapsYear($entry20261229, 2027));

        $entry20270102 = $this->makeStaff('a2', 'Entry 2027-01-02', entryDate: '2027-01-02');
        self::assertTrue(CrossYearStaffSynchronizer::overlapsYear($entry20270102, 2026));
        self::assertTrue(CrossYearStaffSynchronizer::overlapsYear($entry20270102, 2027));

        $entry20270104 = $this->makeStaff('a3', 'Entry 2027-01-04', entryDate: '2027-01-04');
        self::assertFalse(CrossYearStaffSynchronizer::overlapsYear($entry20270104, 2026));
        self::assertTrue(CrossYearStaffSynchronizer::overlapsYear($entry20270104, 2027));

        $entry20270201 = $this->makeStaff('a4', 'Entry 2027-02-01', entryDate: '2027-02-01');
        self::assertFalse(CrossYearStaffSynchronizer::overlapsYear($entry20270201, 2026));
        self::assertTrue(CrossYearStaffSynchronizer::overlapsYear($entry20270201, 2027));

        $earlyExit = $this->makeStaff('a5', 'Early Exit', entryDate: '2025-01-01', exitDate: '2025-12-20');
        self::assertFalse(CrossYearStaffSynchronizer::overlapsYear($earlyExit, 2026));
        self::assertFalse(CrossYearStaffSynchronizer::overlapsYear($earlyExit, 2027));

        $midKw53Exit = $this->makeStaff('a6', 'Mid KW53 Exit', entryDate: '2026-01-01', exitDate: '2026-12-30');
        self::assertTrue(CrossYearStaffSynchronizer::overlapsYear($midKw53Exit, 2026));
        self::assertFalse(CrossYearStaffSynchronizer::overlapsYear($midKw53Exit, 2027));

        $openEnded = $this->makeStaff('a7', 'Open Ended');
        self::assertTrue(CrossYearStaffSynchronizer::overlapsYear($openEnded, 2026));
        self::assertTrue(CrossYearStaffSynchronizer::overlapsYear($openEnded, 2027));
    }

    public function testSyncAfterCreatePropagatesCleanlyIsIdempotentAndResetsCarryoversAcrossCalendarPeriods(): void
    {
        $facilityId = FacilityId::fromString('01950000-0000-7000-8000-000000000010');
        $areaShared = AreaId::fromString('01950000-0000-7000-8000-0000000000a1');
        $areaOnly2027 = AreaId::fromString('01950000-0000-7000-8000-0000000000a2');

        $facility = new FacilitySummary(
            id: $facilityId,
            name: 'Kita Sync Test',
            type: FacilityType::Kita,
            planningYear: 2027,
            annualSummaryCutoffDate: AnnualCutoffDate::calendarYear(),
        );

        $existing2026 = $this->makeStaff('e1', 'Bestand 2026', sortOrder: 3);
        $week53 = new WeekScheduleRecord(weekNumber: 53, facilityDayNotices: [], employeeRows: []);
        $repo = new InMemoryCrossYearWorkspaceRepo([
            2026 => $this->makeSnapshot(
                $facilityId,
                2026,
                [$existing2026],
                [$week53],
                [new FacilityAreaSummary($areaShared, $facilityId, 'Shared', 0)],
            ),
            2027 => $this->makeSnapshot(
                $facilityId,
                2027,
                [$existing2026],
                [],
                [
                    new FacilityAreaSummary($areaShared, $facilityId, 'Shared', 0),
                    new FacilityAreaSummary($areaOnly2027, $facilityId, 'Only 2027', 1),
                ],
            ),
        ]);

        $created = $this->makeStaff(
            'n1',
            'Neu KW53',
            entryDate: '2026-12-29',
            areaId: $areaOnly2027,
            secondaryAreaIds: [$areaShared],
            carryoverLeaveDays: 4.0,
            overtimeCarryoverMinutes: 180,
            annualLeaveDays: 30.0,
            azvDays: 2.0,
            regenerationDays: 1.0,
            sortOrder: 4,
        );

        $sync = new CrossYearStaffSynchronizer($repo, $repo, $repo);
        $sync->syncAfterCreate($facility, $created);
        // Second call must be completely idempotent (0 duplicates)
        $sync->syncAfterCreate($facility, $created);

        $snap2026 = $repo->load($facilityId, 2026);
        self::assertNotNull($snap2026);
        self::assertCount(2, $snap2026->staffMembers);
        self::assertCount(1, $snap2026->weeks);
        self::assertSame(53, $snap2026->weeks[0]->weekNumber);

        $synced = $snap2026->staffMembers[1];
        self::assertTrue($synced->id->equals($created->id));
        self::assertSame('2026-12-29', $synced->entryDate);
        self::assertNull($synced->exitDate);
        self::assertSame(4, $synced->sortOrder);
        // Missing primary area falls back to null; matching secondary area is preserved
        self::assertNull($synced->areaId);
        self::assertCount(1, $synced->secondaryAreaIds);
        self::assertTrue($synced->secondaryAreaIds[0]->equals($areaShared));
        // Calendar-year boundary resets carryovers in the other year while preserving entitlements
        self::assertSame(0.0, $synced->carryoverLeaveDays);
        self::assertSame(0, $synced->overtimeCarryoverMinutes);
        self::assertSame(30.0, $synced->annualLeaveDays);
        self::assertSame(2.0, $synced->azvDays);
        self::assertSame(1.0, $synced->regenerationDays);
        // Full save() was never called; only scoped saveStaffMembers()
        self::assertSame(0, $repo->fullSaveCount);
        self::assertSame(1, $repo->scopedSaveCount);
    }

    public function testSyncAfterCreatePreservesBalancesInsideSameKitaJahrPeriod(): void
    {
        $facilityId = FacilityId::fromString('01950000-0000-7000-8000-000000000020');
        $facility = new FacilitySummary(
            id: $facilityId,
            name: 'Kita Jahr Sync',
            type: FacilityType::Kita,
            planningYear: 2027,
            annualSummaryCutoffDate: AnnualCutoffDate::kitaYear(),
        );

        $repo = new InMemoryCrossYearWorkspaceRepo([
            2026 => $this->makeSnapshot($facilityId, 2026, [], []),
            2027 => $this->makeSnapshot($facilityId, 2027, [], []),
        ]);

        $created = $this->makeStaff(
            'k1',
            'Kita Jahr Neu',
            entryDate: '2026-12-29',
            carryoverLeaveDays: 3.5,
            overtimeCarryoverMinutes: 90,
        );

        (new CrossYearStaffSynchronizer($repo, $repo, $repo))->syncAfterCreate($facility, $created);

        $snap2026 = $repo->load($facilityId, 2026);
        self::assertNotNull($snap2026);
        self::assertCount(1, $snap2026->staffMembers);
        self::assertSame(3.5, $snap2026->staffMembers[0]->carryoverLeaveDays);
        self::assertSame(90, $snap2026->staffMembers[0]->overtimeCarryoverMinutes);
    }

    public function testSyncAfterUpdateAppendsOnRetroactiveEntryPreservesYearBalancesAndNeverDeletes(): void
    {
        $facilityId = FacilityId::fromString('01950000-0000-7000-8000-000000000030');
        $facility = new FacilitySummary(
            id: $facilityId,
            name: 'Kita Update Sync',
            type: FacilityType::Kita,
            planningYear: 2027,
            annualSummaryCutoffDate: AnnualCutoffDate::calendarYear(),
        );

        $before = $this->makeStaff(
            'u1',
            'Spaeter Einstieg',
            entryDate: '2027-02-01',
            carryoverLeaveDays: 5.0,
            overtimeCarryoverMinutes: 120,
            annualLeaveDays: 30.0,
            azvDays: 2.0,
            regenerationDays: 1.0,
        );

        $repo = new InMemoryCrossYearWorkspaceRepo([
            2026 => $this->makeSnapshot($facilityId, 2026, [], []),
            2027 => $this->makeSnapshot($facilityId, 2027, [$before], []),
        ]);

        $sync = new CrossYearStaffSynchronizer($repo, $repo, $repo);

        // No-op when entryDate does not overlap 2026
        $sync->syncAfterUpdate($facility, $before, $before);
        $snap2026Initial = $repo->load($facilityId, 2026);
        self::assertNotNull($snap2026Initial);
        self::assertCount(0, $snap2026Initial->staffMembers);

        // Retroactive move into 2026-W53 appends the member cleanly to 2026
        $afterBackdated = $before->withEmploymentDates('2026-12-29', null);
        $sync->syncAfterUpdate($facility, $before, $afterBackdated);

        $snap2026 = $repo->load($facilityId, 2026);
        self::assertNotNull($snap2026);
        self::assertCount(1, $snap2026->staffMembers);
        self::assertSame('2026-12-29', $snap2026->staffMembers[0]->entryDate);

        // Customize 2026-specific balances and entitlements
        $custom2026 = $snap2026->staffMembers[0]->withOpeningBalances(
            carryoverLeaveDays: 1.5,
            overtimeCarryoverMinutes: -45,
            azvDays: 0.5,
            regenerationDays: 0.0,
            sortOrder: 7,
        );
        $repo->saveStaffMembers($facilityId, 2026, [$custom2026]);
        $savesBefore = $repo->scopedSaveCount;

        // Moving entryDate back forward to 2027-02-01 MUST NOT delete the 2026 row
        // and MUST preserve 2026's year-specific balances and sortOrder.
        $afterMovedForward = $afterBackdated->withEmploymentDates('2027-02-01', null);
        $sync->syncAfterUpdate($facility, $afterBackdated, $afterMovedForward);

        $snap2026After = $repo->load($facilityId, 2026);
        self::assertNotNull($snap2026After);
        self::assertCount(1, $snap2026After->staffMembers);
        $kept2026 = $snap2026After->staffMembers[0];
        self::assertSame('2027-02-01', $kept2026->entryDate);
        self::assertSame(1.5, $kept2026->carryoverLeaveDays);
        self::assertSame(-45, $kept2026->overtimeCarryoverMinutes);
        self::assertSame(0.5, $kept2026->azvDays);
        self::assertSame(0.0, $kept2026->regenerationDays);
        self::assertSame(7, $kept2026->sortOrder);
        self::assertSame($savesBefore + 1, $repo->scopedSaveCount);

        // Unrelated update (dates unchanged) performs zero writes on already-present year
        $sync->syncAfterUpdate($facility, $afterMovedForward, $afterMovedForward);
        self::assertSame($savesBefore + 1, $repo->scopedSaveCount);
    }

    public function testNullCatalogSafelyNoOps(): void
    {
        $facilityId = FacilityId::fromString('01950000-0000-7000-8000-000000000040');
        $facility = new FacilitySummary(
            id: $facilityId,
            name: 'No Catalog',
            type: FacilityType::Kita,
            planningYear: 2027,
        );
        $repo = new InMemoryCrossYearWorkspaceRepo([
            2026 => $this->makeSnapshot($facilityId, 2026, [], []),
        ]);
        $staff = $this->makeStaff('nc1', 'Test', entryDate: '2026-12-29');

        $sync = new CrossYearStaffSynchronizer(null, $repo, $repo);
        $sync->syncAfterCreate($facility, $staff);
        $sync->syncAfterUpdate($facility, $staff, $staff->withEmploymentDates('2026-12-30', null));

        self::assertSame(0, $repo->scopedSaveCount);
        self::assertSame(0, $repo->fullSaveCount);
    }

    /**
     * @param list<AreaId> $secondaryAreaIds
     */
    private function makeStaff(
        string $suffix,
        string $name,
        ?string $entryDate = null,
        ?string $exitDate = null,
        ?AreaId $areaId = null,
        array $secondaryAreaIds = [],
        float $carryoverLeaveDays = 0.0,
        int $overtimeCarryoverMinutes = 0,
        float $annualLeaveDays = 30.0,
        float $azvDays = 0.0,
        float $regenerationDays = 0.0,
        int $sortOrder = 0,
    ): StaffMemberRecord {
        $hex = substr(md5($suffix), 0, 12);

        return new StaffMemberRecord(
            id: StaffId::fromString(sprintf('01950000-0000-7000-8000-%s', $hex)),
            displayName: $name,
            personnelNumber: null,
            areaId: $areaId,
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 39.0,
            annualLeaveDays: $annualLeaveDays,
            carryoverLeaveDays: $carryoverLeaveDays,
            overtimeCarryoverMinutes: $overtimeCarryoverMinutes,
            azvDays: $azvDays,
            regenerationDays: $regenerationDays,
            sortOrder: $sortOrder,
            isActive: true,
            secondaryAreaIds: $secondaryAreaIds,
            entryDate: $entryDate,
            exitDate: $exitDate,
        );
    }

    /**
     * @param list<StaffMemberRecord>   $staffMembers
     * @param list<WeekScheduleRecord>  $weeks
     * @param list<FacilityAreaSummary> $areas
     */
    private function makeSnapshot(
        FacilityId $facilityId,
        int $year,
        array $staffMembers,
        array $weeks,
        array $areas = [],
    ): WorkspaceSnapshot {
        return new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: $year,
            facilityName: 'Test Kita',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: $areas,
            staffMembers: $staffMembers,
            weeks: $weeks,
        );
    }
}

final class InMemoryCrossYearWorkspaceRepo implements PlanningWorkspaceRepositoryInterface, MultiYearWorkspaceCatalogInterface, ScopedWorkspaceWriterInterface
{
    public int $fullSaveCount = 0;
    public int $scopedSaveCount = 0;

    /**
     * @param array<int, WorkspaceSnapshot> $snapshotsByYear
     */
    public function __construct(
        private array $snapshotsByYear,
    ) {
    }

    public function load(FacilityId $facilityId, int $planningYear): ?WorkspaceSnapshot
    {
        return $this->snapshotsByYear[$planningYear] ?? null;
    }

    public function save(WorkspaceSnapshot $snapshot): void
    {
        ++$this->fullSaveCount;
        $this->snapshotsByYear[$snapshot->planningYear] = $snapshot;
    }

    public function delete(FacilityId $facilityId, int $planningYear): void
    {
        unset($this->snapshotsByYear[$planningYear]);
    }

    public function hasWorkspace(FacilityId $facilityId, int $planningYear): bool
    {
        return isset($this->snapshotsByYear[$planningYear]);
    }

    public function isDirty(FacilityId $facilityId, int $planningYear): bool
    {
        return false;
    }

    public function listAvailableYears(FacilityId $facilityId): array
    {
        $years = array_keys($this->snapshotsByYear);
        sort($years);

        return $years;
    }

    public function saveStaffMembers(FacilityId $facilityId, int $planningYear, array $staffMembers): void
    {
        ++$this->scopedSaveCount;
        $existing = $this->snapshotsByYear[$planningYear] ?? null;
        if ($existing === null) {
            return;
        }
        $this->snapshotsByYear[$planningYear] = $existing->withStaffMembers($staffMembers);
    }

    public function saveWeek(FacilityId $facilityId, int $planningYear, WeekScheduleRecord $week): void
    {
        throw new \LogicException('Not expected in this test.');
    }

    public function deleteWeek(FacilityId $facilityId, int $planningYear, int $weekNumber): void
    {
        throw new \LogicException('Not expected in this test.');
    }

    public function saveWeeks(FacilityId $facilityId, int $planningYear, array $weeks): void
    {
        throw new \LogicException('Not expected in this test.');
    }

    public function initializeYearIfEmpty(
        FacilityId $facilityId,
        int $planningYear,
        array $staffMembers,
        ?AutomationConfigRecord $automationConfig = null,
    ): bool {
        throw new \LogicException('Not expected in this test.');
    }

    public function saveWeekWithRosterFallback(
        FacilityId $facilityId,
        int $planningYear,
        WeekScheduleRecord $week,
        bool $shouldPersistWeek,
        array $fallbackStaffMembers,
        ?AutomationConfigRecord $fallbackAutomationConfig = null,
    ): void {
        throw new \LogicException('Not expected in this test.');
    }

    public function deleteStaffMemberFromYear(FacilityId $facilityId, int $planningYear, StaffId $staffId): void
    {
        throw new \LogicException('Not expected in this test.');
    }

    public function saveAutomationConfig(
        FacilityId $facilityId,
        int $planningYear,
        ?AutomationConfigRecord $automationConfig,
    ): void {
        throw new \LogicException('Not expected in this test.');
    }
}
