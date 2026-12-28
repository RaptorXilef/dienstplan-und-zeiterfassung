<?php

declare(strict_types=1);

namespace App\Tests\Unit\ShiftPlanning;

use App\Automation\Domain\ApplyConflictMode;
use App\Automation\Domain\AutoSchedule\AutoScheduleRequest;
use App\Automation\Domain\AutoSchedule\AutoScheduleSolver;
use App\Automation\Domain\StaffingCoverageEvaluator;
use App\Contracts\Automation\CoverageStatus;
use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityAreaSummary;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Workspace\AutomationConfigRecord;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeSchedulingProfileRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\FairnessPolicyRecord;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffingRuleRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\StaffQualification;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use PHPUnit\Framework\TestCase;

final class OverlappingShiftCoverageTest extends TestCase
{
    private StaffingCoverageEvaluator $evaluator;
    private AutoScheduleSolver $solver;

    protected function setUp(): void
    {
        $this->evaluator = new StaffingCoverageEvaluator();
        $this->solver = new AutoScheduleSolver();
    }

    public function testOverlappingEarlyAndLateShiftsSatisfyLongAreaRuleWithZeroViolations(): void
    {
        $area1 = AreaId::fromString('0195b6a0-0000-7000-8000-000000009001');
        $staffA = $this->makeSpecialist('0195b6a0-0000-7000-8000-000000009101', 'Fachkraft Frueh', $area1, 0);
        $staffB = $this->makeSpecialist('0195b6a0-0000-7000-8000-000000009102', 'Fachkraft Spaet', $area1, 1);

        $rule = new StaffingRuleRecord(
            id: '0195b6a0-0000-7000-8000-000000009201',
            name: 'Bereich 1 Kernbesetzung',
            areaId: $area1,
            weekdays: [1],
            shiftTypeId: null,
            startHour: 7,
            startMinute: 30,
            endHour: 16,
            endMinute: 0,
            minStaff: 1,
            idealStaff: null,
            maxStaff: null,
            minQualifiedAdults: 1,
        );

        // Staff A works 06:15-12:15, Staff B works 11:30-17:30
        // Atomic slices inside [07:30, 16:00]: 07:30-11:30 (A), 11:30-12:15 (A+B), 12:15-16:00 (B)
        $week = new WeekScheduleRecord(
            weekNumber: 12,
            employeeRows: [
                new EmployeeWeekRecord($staffA->id, [
                    1 => new DayEntryRecord(1, block1: new ShiftBlockRecord(6, 15, 12, 15)),
                ]),
                new EmployeeWeekRecord($staffB->id, [
                    1 => new DayEntryRecord(1, block1: new ShiftBlockRecord(11, 30, 17, 30)),
                ]),
            ],
        );

        $report = $this->evaluator->evaluate(
            weekSchedule: $week,
            staffMembers: [$staffA, $staffB],
            rules: [$rule],
            areaNamesById: [$area1->toString() => 'Bereich 1'],
            planningYear: 2026,
        );

        self::assertSame(0, $report->violationCount);
        self::assertSame(0, $report->belowIdealCount);
        self::assertSame(1, $report->optimalCount);
        self::assertSame(CoverageStatus::Optimal, $report->overallStatus());
        self::assertCount(1, $report->findings);

        $finding = $report->findings[0];
        self::assertSame(1, $finding->minObservedStaff);
        self::assertSame(2, $finding->maxObservedStaff);
        self::assertSame(1, $finding->minObservedQualifiedAdults);
        self::assertSame([], $finding->issues);
    }

    public function testFifteenMinuteHandoverGapReportsOnlyExactGapWindow(): void
    {
        $area1 = AreaId::fromString('0195b6a0-0000-7000-8000-000000009001');
        $staffA = $this->makeSpecialist('0195b6a0-0000-7000-8000-000000009101', 'Fachkraft Frueh', $area1, 0);
        $staffB = $this->makeSpecialist('0195b6a0-0000-7000-8000-000000009102', 'Fachkraft Spaet', $area1, 1);

        $rule = new StaffingRuleRecord(
            id: '0195b6a0-0000-7000-8000-000000009201',
            name: 'Bereich 1 Kernbesetzung',
            areaId: $area1,
            weekdays: [1],
            shiftTypeId: null,
            startHour: 7,
            startMinute: 30,
            endHour: 16,
            endMinute: 0,
            minStaff: 1,
            idealStaff: null,
            maxStaff: null,
            minQualifiedAdults: 1,
        );

        // Staff A leaves at 11:15, Staff B starts at 11:30 -> exact 15-minute gap 11:15-11:30
        $week = new WeekScheduleRecord(
            weekNumber: 12,
            employeeRows: [
                new EmployeeWeekRecord($staffA->id, [
                    1 => new DayEntryRecord(1, block1: new ShiftBlockRecord(6, 15, 11, 15)),
                ]),
                new EmployeeWeekRecord($staffB->id, [
                    1 => new DayEntryRecord(1, block1: new ShiftBlockRecord(11, 30, 17, 30)),
                ]),
            ],
        );

        $report = $this->evaluator->evaluate(
            weekSchedule: $week,
            staffMembers: [$staffA, $staffB],
            rules: [$rule],
            areaNamesById: [$area1->toString() => 'Bereich 1'],
            planningYear: 2026,
        );

        self::assertSame(1, $report->violationCount);
        self::assertSame(CoverageStatus::Violation, $report->overallStatus());
        self::assertCount(1, $report->findings);

        $finding = $report->findings[0];
        self::assertSame(0, $finding->minObservedStaff);
        self::assertSame(1, $finding->maxObservedStaff);
        self::assertSame(0, $finding->minObservedQualifiedAdults);
        self::assertCount(1, $finding->issues);

        $gap = $finding->issues[0];
        self::assertSame('11:15', $gap->startFormatted);
        self::assertSame('11:30', $gap->endFormatted);
        self::assertSame(0, $gap->observedStaff);
        self::assertSame(0, $gap->observedQualifiedAdults);
        self::assertTrue($gap->isHardViolation);
    }

    public function testAutoScheduleSolverSatisfiesLongWindowWithTwoOverlappingSixHourShifts(): void
    {
        $facilityId = FacilityId::fromString('0195b6a0-0000-7000-8000-000000009000');
        $area1 = AreaId::fromString('0195b6a0-0000-7000-8000-000000009001');

        // Two 30h/5d (6h/day) qualified specialists: neither can cover an 8.5h window (07:30-16:00) alone!
        $staffA = $this->makeSpecialist('0195b6a0-0000-7000-8000-000000009101', 'Fachkraft A', $area1, 0, 30.0);
        $staffB = $this->makeSpecialist('0195b6a0-0000-7000-8000-000000009102', 'Fachkraft B', $area1, 1, 30.0);

        $longAreaRule = new StaffingRuleRecord(
            id: '0195b6a0-0000-7000-8000-000000009201',
            name: 'Bereich 1 Ganztag',
            areaId: $area1,
            weekdays: [1, 2, 3, 4, 5],
            shiftTypeId: null,
            startHour: 7,
            startMinute: 30,
            endHour: 16,
            endMinute: 0,
            minStaff: 1,
            idealStaff: null,
            maxStaff: null,
            minQualifiedAdults: 1,
        );

        $config = new AutomationConfigRecord(
            shiftTypes: [],
            staffingRules: [$longAreaRule],
            employeeProfiles: [
                new EmployeeSchedulingProfileRecord($staffA->id, earliestStartHour: 6, earliestStartMinute: 15, latestEndHour: 17, latestEndMinute: 30),
                new EmployeeSchedulingProfileRecord($staffB->id, earliestStartHour: 6, earliestStartMinute: 15, latestEndHour: 17, latestEndMinute: 30),
            ],
            fairnessPolicy: new FairnessPolicyRecord(),
        );

        $snapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: 'Kita Uebergabe',
            facilityType: FacilityType::Kita->value,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [new FacilityAreaSummary($area1, $facilityId, 'Bereich 1', 0)],
            staffMembers: [$staffA, $staffB],
            weeks: [],
            automationConfig: $config,
        );

        $result = $this->solver->solve(new AutoScheduleRequest(
            snapshot: $snapshot,
            fromWeek: 12,
            toWeek: 12,
            conflictMode: ApplyConflictMode::PreserveAbsencesAndExisting,
        ));

        self::assertCount(1, $result->weeks);
        $draftWeek = $result->weeks[0];

        self::assertSame(
            0,
            $draftWeek->coverageReport->violationCount,
            'Solver must satisfy 07:30-16:00 using two overlapping 6h shifts without demanding a single 8.5h shift. Issues: '.implode(' | ', $result->diagnostics->coverageExplanations),
        );
        self::assertSame(CoverageStatus::Optimal, $draftWeek->coverageReport->overallStatus());

        // Verify each shift is strictly 6h (360 min) and together they cover [07:30, 16:00] with overlap
        foreach ($draftWeek->schedule->employeeRows as $row) {
            for ($d = 1; $d <= 5; ++$d) {
                $block = $row->days[$d]->block1 ?? null;
                self::assertNotNull($block);
                $duration = (($block->endHour * 60) + $block->endMinute) - (($block->startHour * 60) + $block->startMinute);
                self::assertSame(360, $duration);
            }
        }
    }

    public function testAutoScheduleSolverFillsSecondHalfAfterPinnedEarlyShiftWithOverlap(): void
    {
        $facilityId = FacilityId::fromString('0195b6a0-0000-7000-8000-000000009000');
        $area1 = AreaId::fromString('0195b6a0-0000-7000-8000-000000009001');

        $staffA = $this->makeSpecialist('0195b6a0-0000-7000-8000-000000009101', 'Fachkraft Frueh', $area1, 0, 30.0);
        $staffB = $this->makeSpecialist('0195b6a0-0000-7000-8000-000000009102', 'Fachkraft Spaet', $area1, 1, 30.0);

        $longAreaRule = new StaffingRuleRecord(
            id: '0195b6a0-0000-7000-8000-000000009201',
            name: 'Bereich 1 Ganztag',
            areaId: $area1,
            weekdays: [1],
            shiftTypeId: null,
            startHour: 7,
            startMinute: 30,
            endHour: 16,
            endMinute: 0,
            minStaff: 1,
            idealStaff: null,
            maxStaff: null,
            minQualifiedAdults: 1,
        );

        $config = new AutomationConfigRecord(
            shiftTypes: [],
            staffingRules: [$longAreaRule],
            employeeProfiles: [
                new EmployeeSchedulingProfileRecord($staffA->id, earliestStartHour: 6, earliestStartMinute: 15, latestEndHour: 17, latestEndMinute: 30),
                new EmployeeSchedulingProfileRecord($staffB->id, earliestStartHour: 6, earliestStartMinute: 15, latestEndHour: 17, latestEndMinute: 30),
            ],
            fairnessPolicy: new FairnessPolicyRecord(),
        );

        // Staff A is already manually scheduled 06:15-12:15 on Monday
        $seededWeek = new WeekScheduleRecord(
            weekNumber: 12,
            employeeRows: [
                new EmployeeWeekRecord($staffA->id, [
                    1 => new DayEntryRecord(1, block1: new ShiftBlockRecord(6, 15, 12, 15)),
                ]),
            ],
        );

        $snapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: 'Kita Uebergabe',
            facilityType: FacilityType::Kita->value,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [new FacilityAreaSummary($area1, $facilityId, 'Bereich 1', 0)],
            staffMembers: [$staffA, $staffB],
            weeks: [$seededWeek],
            automationConfig: $config,
        );

        $result = $this->solver->solve(new AutoScheduleRequest(
            snapshot: $snapshot,
            fromWeek: 12,
            toWeek: 12,
            conflictMode: ApplyConflictMode::PreserveAbsencesAndExisting,
        ));

        $draftWeek = $result->weeks[0];
        self::assertSame(0, $draftWeek->coverageReport->violationCount);
        self::assertSame(CoverageStatus::Optimal, $draftWeek->coverageReport->overallStatus());

        $rowsByStaff = [];
        foreach ($draftWeek->schedule->employeeRows as $row) {
            $rowsByStaff[$row->staffId->toString()] = $row;
        }

        // Staff A's existing 06:15-12:15 shift is preserved; Staff B covers 12:15 through 16:00 via overlap
        $blockA = $rowsByStaff[$staffA->id->toString()]->days[1]->block1 ?? null;
        $blockB = $rowsByStaff[$staffB->id->toString()]->days[1]->block1 ?? null;
        self::assertNotNull($blockA);
        self::assertNotNull($blockB);
        self::assertSame(375, ($blockA->startHour * 60) + $blockA->startMinute);
        self::assertSame(735, ($blockA->endHour * 60) + $blockA->endMinute);
        self::assertLessThanOrEqual(735, ($blockB->startHour * 60) + $blockB->startMinute);
        self::assertGreaterThanOrEqual(960, ($blockB->endHour * 60) + $blockB->endMinute);
    }

    private function makeSpecialist(
        string $id,
        string $name,
        AreaId $areaId,
        int $sortOrder,
        float $weeklyHours = 30.0,
    ): StaffMemberRecord {
        return new StaffMemberRecord(
            id: StaffId::fromString($id),
            displayName: $name,
            personnelNumber: null,
            areaId: $areaId,
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: $weeklyHours,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 0.0,
            overtimeCarryoverMinutes: 0,
            azvDays: 0.0,
            regenerationDays: 0.0,
            sortOrder: $sortOrder,
            isActive: true,
            qualification: StaffQualification::Fachkraft,
            isKeyHolder: true,
        );
    }
}
