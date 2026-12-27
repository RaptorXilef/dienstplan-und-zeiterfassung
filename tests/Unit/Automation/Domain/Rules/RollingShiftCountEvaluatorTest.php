<?php

declare(strict_types=1);

namespace App\Tests\Unit\Automation\Domain\Rules;

use App\Automation\Domain\AutoSchedule\AutoScheduleRequest;
use App\Automation\Domain\AutoSchedule\AutoScheduleSolver;
use App\Automation\Domain\Rules\RollingShiftCountEvaluator;
use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Workspace\AutomationConfigRecord;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeSchedulingProfileRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\FairnessPolicyRecord;
use App\Contracts\Workspace\RollingRulePeriod;
use App\Contracts\Workspace\RulePriority;
use App\Contracts\Workspace\RuleTemplateRecord;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\ShiftTypeRecord;
use App\Contracts\Workspace\StaffingRuleRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\StaffQualification;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use PHPUnit\Framework\TestCase;

final class RollingShiftCountEvaluatorTest extends TestCase
{
    public function testCountsCrossYearLateAndFridayShiftsAcrossNewYear(): void
    {
        $staffId = StaffId::fromString('0195b6a0-0000-7000-8000-00000000b001');
        $lateBlock = new ShiftBlockRecord(9, 0, 17, 30);

        // 2025 KW 50 (Fri 2025-12-12) and KW 52 (Mon 2025-12-22)
        $weeksByYear = [
            2025 => [
                50 => new WeekScheduleRecord(50, [], [
                    new EmployeeWeekRecord($staffId, [
                        5 => new DayEntryRecord(5, block1: $lateBlock),
                    ]),
                ]),
                52 => new WeekScheduleRecord(52, [], [
                    new EmployeeWeekRecord($staffId, [
                        1 => new DayEntryRecord(1, block1: $lateBlock),
                    ]),
                ]),
            ],
            2026 => [
                1 => new WeekScheduleRecord(1, [], [
                    new EmployeeWeekRecord($staffId, [
                        2 => new DayEntryRecord(2, block1: $lateBlock),
                    ]),
                ]),
            ],
        ];

        $evaluator = RollingShiftCountEvaluator::fromWeeksByYear(
            weeksByYear: $weeksByYear,
            lateWindowStart: 900, // 15:00
            lateWindowEnd: 1050, // 17:30
            earlyWindow: [375, 450],
            lateGapWindow: null,
        );

        $refJan8 = new \DateTimeImmutable('2026-01-08', new \DateTimeZone('UTC'));
        // All 3 shifts fall within 60 days ending 2026-01-08 (2025-11-10 .. 2026-01-08)
        self::assertSame(3, $evaluator->countInPeriod($staffId->toString(), 'late', $refJan8, RollingRulePeriod::days(60)));
        // Only 2 shifts fall within 20 days ending 2026-01-08 (2025-12-20 .. 2026-01-08)
        self::assertSame(2, $evaluator->countInPeriod($staffId->toString(), 'late', $refJan8, RollingRulePeriod::days(20)));
        // 2 months ending 2026-01-08 includes all 3
        self::assertSame(3, $evaluator->countInPeriod($staffId->toString(), 'late', $refJan8, RollingRulePeriod::months(2)));

        // Prior Friday late shift in KW 50 (2025-12-12) is seen from Friday KW 01 2026 (2026-01-02) in 4-week window!
        $friKw1 = new \DateTimeImmutable('2026-01-02', new \DateTimeZone('UTC'));
        self::assertSame(1, $evaluator->countPriorFridayLateInPeriod($staffId->toString(), $friKw1, RollingRulePeriod::weeks(4)));
    }

    public function testAutoScheduleSolverEnforcesCrossYear60DayRollingLimitFromRuleTemplate(): void
    {
        $facilityId = FacilityId::fromString('0195b6a0-0000-7000-8000-00000000b100');
        $staffA = StaffId::fromString('0195b6a0-0000-7000-8000-00000000b101');
        $staffB = StaffId::fromString('0195b6a0-0000-7000-8000-00000000b102');

        $earlyShiftType = new ShiftTypeRecord('st-fd', 'FD', 'Fruehdienst', 6, 15, 7, 30);
        $lateShiftType = new ShiftTypeRecord('st-sd', 'SD', 'Spaetdienst', 15, 0, 17, 30);
        $ruleLate = new StaffingRuleRecord(
            id: 'rule-late',
            name: 'Spaetdienst',
            areaId: null,
            weekdays: [1],
            shiftTypeId: 'st-sd',
            startHour: 15,
            startMinute: 0,
            endHour: 17,
            endMinute: 30,
            minStaff: 1,
            minQualifiedAdults: 1,
        );

        $tplMaxTwoIn60Days = new RuleTemplateRecord(
            id: 'tpl-max-2-60d',
            name: 'Max 2 Spaetdienste in 60 Tagen',
            priority: RulePriority::Must,
            maxShiftTypeId: 'st-sd',
            maxShiftCount: 2,
            maxShiftPeriod: RollingRulePeriod::days(60),
        );

        $memberA = new StaffMemberRecord(
            id: $staffA,
            displayName: 'Anna Altlast',
            personnelNumber: 'A1',
            areaId: null,
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 40.0,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 0.0,
            overtimeCarryoverMinutes: 0,
            azvDays: 0.0,
            regenerationDays: 0.0,
            sortOrder: 1,
            isActive: true,
            qualification: StaffQualification::Fachkraft,
            isKeyHolder: true,
        );
        $memberB = new StaffMemberRecord(
            id: $staffB,
            displayName: 'Berta Frei',
            personnelNumber: 'B2',
            areaId: null,
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 40.0,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 0.0,
            overtimeCarryoverMinutes: 0,
            azvDays: 0.0,
            regenerationDays: 0.0,
            sortOrder: 2,
            isActive: true,
            qualification: StaffQualification::Fachkraft,
            isKeyHolder: true,
        );

        $config = new AutomationConfigRecord(
            shiftTypes: [$earlyShiftType, $lateShiftType],
            staffingRules: [$ruleLate],
            employeeProfiles: [
                new EmployeeSchedulingProfileRecord(
                    staffId: $staffA,
                    assignedRuleTemplateIds: ['tpl-max-2-60d'],
                ),
            ],
            fairnessPolicy: new FairnessPolicyRecord(
                defaultTargetLateShiftsPerWeek: 1,
                defaultMaxLateShiftsPerWeek: 3,
                lateShiftTypeCode: 'sd',
            ),
        );

        $snapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: 'Kita Rolling Test',
            facilityType: 'kita',
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            staffMembers: [$memberA, $memberB],
            automationConfig: $config,
        );

        // Anna already worked 2 late shifts in December 2025 (within 60 days of KW 02 2026!)
        $lateBlock = new ShiftBlockRecord(9, 0, 17, 30);
        $priorYearWeeks = [
            2025 => [
                50 => new WeekScheduleRecord(50, [], [
                    new EmployeeWeekRecord($staffA, [1 => new DayEntryRecord(1, block1: $lateBlock)]),
                ]),
                51 => new WeekScheduleRecord(51, [], [
                    new EmployeeWeekRecord($staffA, [1 => new DayEntryRecord(1, block1: $lateBlock)]),
                ]),
            ],
        ];

        $solver = new AutoScheduleSolver();
        $result = $solver->solve(new AutoScheduleRequest(
            snapshot: $snapshot,
            fromWeek: 2,
            toWeek: 2,
            priorYearWeeks: $priorYearWeeks,
            ruleTemplates: [$tplMaxTwoIn60Days],
        ));

        $week2 = $result->weeks[0]->schedule;
        $rowA = null;
        $rowB = null;
        foreach ($week2->employeeRows as $row) {
            if ($row->staffId->equals($staffA)) {
                $rowA = $row;
            } elseif ($row->staffId->equals($staffB)) {
                $rowB = $row;
            }
        }

        // Anna MUST NOT get Monday late shift (her 60-day cap of 2 is already reached from Dec 2025)
        $monA = $rowA?->days[1]->block1 ?? null;
        $monB = $rowB?->days[1]->block1 ?? null;
        self::assertNotNull($monB);
        self::assertSame(17, $monB->endHour);
        self::assertSame(30, $monB->endMinute);
        if ($monA !== null) {
            self::assertLessThan(17 * 60 + 30, ($monA->endHour * 60) + $monA->endMinute);
        }
    }
}
