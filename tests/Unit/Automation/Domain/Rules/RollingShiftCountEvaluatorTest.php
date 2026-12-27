<?php

declare(strict_types=1);

namespace App\Tests\Unit\Automation\Domain\Rules;

use App\Automation\Domain\AutoSchedule\AutoScheduleRequest;
use App\Automation\Domain\AutoSchedule\AutoScheduleSolver;
use App\Automation\Domain\Rules\RollingShiftCountEvaluator;
use App\Automation\Domain\StaffingCoverageEvaluator;
use App\Contracts\Automation\CoverageStatus;
use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityAreaSummary;
use App\Contracts\Workspace\AutomationConfigRecord;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeSchedulingProfileRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\FairnessLimitRuleRecord;
use App\Contracts\Workspace\FairnessLimitTargetMode;
use App\Contracts\Workspace\FairnessPolicyRecord;
use App\Contracts\Workspace\PlanningCellState;
use App\Contracts\Workspace\RollingRulePeriod;
use App\Contracts\Workspace\RulePriority;
use App\Contracts\Workspace\RuleTemplateRecord;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\ShiftTypeRecord;
use App\Contracts\Workspace\StaffingRuleRecord;
use App\Contracts\Workspace\StaffingRuleScopeMode;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\StaffQualification;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\SharedKernel\Domain\AreaId;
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

    public function testTargetRangeSkippingEarlyLateGapBlock2AdditionalBlocksAndExactDateBoundaries(): void
    {
        $staffId = StaffId::fromString('0195b6a0-0000-7000-8000-00000000b201');
        $staffKey = $staffId->toString();
        $otherKey = '0195b6a0-0000-7000-8000-00000000b299';

        // 2026 KW 10: Mon 2026-03-02 .. Fri 2026-03-06, Sat 2026-03-07
        // 2026 KW 11: Mon 2026-03-09 .. Fri 2026-03-13
        $weeksByYear = [
            2026 => [
                10 => new WeekScheduleRecord(10, [], [
                    new EmployeeWeekRecord($staffId, [
                        // Mon: early shift in block1 (exact window 06:15-07:30)
                        1 => new DayEntryRecord(1, block1: new ShiftBlockRecord(6, 15, 7, 30)),
                        // Tue: late_gap shift in block2 (16:00-16:30), block1 doesn't cover any phase
                        2 => new DayEntryRecord(2, block1: new ShiftBlockRecord(9, 0, 12, 0), block2: new ShiftBlockRecord(16, 0, 16, 30)),
                        // Wed: late shift in additionalBlocks (16:30-17:30)
                        3 => new DayEntryRecord(3, block1: new ShiftBlockRecord(9, 0, 11, 0), additionalBlocks: [new ShiftBlockRecord(16, 30, 17, 30)]),
                        // Thu: empty day (no block) -> ignored
                        4 => new DayEntryRecord(4, dayNote: 'Urlaub'),
                        // Fri: late shift (Friday!)
                        5 => new DayEntryRecord(5, block1: new ShiftBlockRecord(16, 30, 17, 30)),
                        // Sat (day 6): weekend late shift -> counted in 1..7 rolling window!
                        6 => new DayEntryRecord(6, block1: new ShiftBlockRecord(16, 30, 17, 30)),
                    ]),
                ]),
                11 => new WeekScheduleRecord(11, [], [
                    new EmployeeWeekRecord($staffId, [
                        // Mon: replaceable Auto early shift
                        1 => new DayEntryRecord(1, block1: new ShiftBlockRecord(6, 15, 14, 45), autoGenerated: true, planningState: PlanningCellState::Auto),
                        // Tue: Pinned early shift (protected even with skipReplaceableAutoInTargetRange=true!)
                        2 => new DayEntryRecord(2, block1: new ShiftBlockRecord(6, 15, 14, 45), autoGenerated: false, planningState: PlanningCellState::Pinned),
                        // Wed: Manual early shift (protected!)
                        3 => new DayEntryRecord(3, block1: new ShiftBlockRecord(6, 15, 14, 45), autoGenerated: false, planningState: PlanningCellState::Manual),
                        // Fri: Friday late shift on 2026-03-13
                        5 => new DayEntryRecord(5, block1: new ShiftBlockRecord(9, 0, 17, 30)),
                    ]),
                ]),
            ],
        ];

        $full = RollingShiftCountEvaluator::fromWeeksByYear(
            weeksByYear: $weeksByYear,
            lateWindowStart: 16 * 60 + 30,
            lateWindowEnd: 17 * 60 + 30,
            earlyWindow: [6 * 60 + 15, 7 * 60 + 30],
            lateGapWindow: [16 * 60, 16 * 60 + 30],
        );

        $refMar13 = new \DateTimeImmutable('2026-03-13', new \DateTimeZone('UTC'));
        // Early: Mon KW10 + Mon/Tue/Wed KW11 = 4
        self::assertSame(4, $full->countInPeriod($staffKey, 'early', $refMar13, RollingRulePeriod::days(30)));
        // Late_gap: Tue KW10 + Fri KW11 (09:00-17:30 covers 16:00-16:30 too!) = 2
        self::assertSame(2, $full->countInPeriod($staffKey, 'late_gap', $refMar13, RollingRulePeriod::days(30)));
        // Late: Wed KW10 (additionalBlocks) + Fri KW10 + Sat KW10 + Fri KW11 = 4
        self::assertSame(4, $full->countInPeriod($staffKey, 'late', $refMar13, RollingRulePeriod::days(30)));
        // Window + weekday-aware count for Saturday only (day 6) -> 1
        self::assertSame(1, $full->countMatchingWindow($staffKey, $refMar13, RollingRulePeriod::days(30), 16 * 60 + 30, 17 * 60 + 30, [6]));

        // Unknown staff returns 0
        self::assertSame(0, $full->countInPeriod($otherKey, 'late', $refMar13, RollingRulePeriod::days(30)));
        self::assertSame(0, $full->countPriorFridayLateInPeriod($otherKey, $refMar13, RollingRulePeriod::weeks(4)));
        self::assertSame(0, $full->totalFridayLateCount($otherKey));

        // Exact inclusive start & end boundary checks for countInPeriod (Mon KW10 = 2026-03-02):
        // 1-day window on 2026-03-02 includes 2026-03-02 (1), 1-day window on 2026-03-01 excludes it (0), 2026-03-03 excludes it (0)
        self::assertSame(1, $full->countInPeriod($staffKey, 'early', new \DateTimeImmutable('2026-03-02', new \DateTimeZone('UTC')), RollingRulePeriod::days(1)));
        self::assertSame(0, $full->countInPeriod($staffKey, 'early', new \DateTimeImmutable('2026-03-01', new \DateTimeZone('UTC')), RollingRulePeriod::days(1)));
        self::assertSame(0, $full->countInPeriod($staffKey, 'early', new \DateTimeImmutable('2026-03-03', new \DateTimeZone('UTC')), RollingRulePeriod::days(1)));

        // countPriorFridayLateInPeriod strictly BEFORE referenceDate:
        // Total Friday late shifts = 2 (2026-03-06 and 2026-03-13)
        self::assertSame(2, $full->totalFridayLateCount($staffKey));
        // On 2026-03-13 itself: only prior Friday (2026-03-06) counts -> 1!
        self::assertSame(1, $full->countPriorFridayLateInPeriod($staffKey, $refMar13, RollingRulePeriod::days(8)));
        // Exact start boundary: 8 days ending 2026-03-13 starts on 2026-03-06 (included -> 1); 7 days starts on 2026-03-07 (excluded -> 0)!
        self::assertSame(0, $full->countPriorFridayLateInPeriod($staffKey, $refMar13, RollingRulePeriod::days(7)));

        // skipAllInTargetRange=true for KW 11 skips ALL shifts in KW 11 while keeping KW 10!
        $skipAllKw11 = RollingShiftCountEvaluator::fromWeeksByYear(
            weeksByYear: $weeksByYear,
            lateWindowStart: 16 * 60 + 30,
            lateWindowEnd: 17 * 60 + 30,
            earlyWindow: [6 * 60 + 15, 7 * 60 + 30],
            lateGapWindow: [16 * 60, 16 * 60 + 30],
            targetYear: 2026,
            skipFromWeek: 11,
            skipToWeek: 11,
            skipAllInTargetRange: true,
        );
        self::assertSame(1, $skipAllKw11->countInPeriod($staffKey, 'early', $refMar13, RollingRulePeriod::days(30)));
        self::assertSame(1, $skipAllKw11->totalFridayLateCount($staffKey));

        // skipReplaceableAutoInTargetRange=true for KW 11 skips ONLY Mon Auto, keeping Tue Pinned + Wed Manual + KW 10!
        $skipAutoKw11 = RollingShiftCountEvaluator::fromWeeksByYear(
            weeksByYear: $weeksByYear,
            lateWindowStart: 16 * 60 + 30,
            lateWindowEnd: 17 * 60 + 30,
            earlyWindow: [6 * 60 + 15, 7 * 60 + 30],
            lateGapWindow: [16 * 60, 16 * 60 + 30],
            targetYear: 2026,
            skipFromWeek: 11,
            skipToWeek: 11,
            skipReplaceableAutoInTargetRange: true,
        );
        self::assertSame(3, $skipAutoKw11->countInPeriod($staffKey, 'early', $refMar13, RollingRulePeriod::days(30)));
    }

    public function testEachAreaCoverageAndUnifiedFairnessManualRangeEnforcement(): void
    {
        $facilityId = FacilityId::fromString('0195b6a0-0000-7000-8000-00000000b300');
        $areaA = AreaId::fromString('0195b6a0-0000-7000-8000-00000000b311');
        $areaB = AreaId::fromString('0195b6a0-0000-7000-8000-00000000b312');
        $areaC = AreaId::fromString('0195b6a0-0000-7000-8000-00000000b313');

        $staffA1 = StaffId::fromString('0195b6a0-0000-7000-8000-00000000b321');
        $staffA2 = StaffId::fromString('0195b6a0-0000-7000-8000-00000000b322');
        $staffB1 = StaffId::fromString('0195b6a0-0000-7000-8000-00000000b323');

        $makeStaff = static fn (StaffId $id, string $name, AreaId $areaId, int $sort): StaffMemberRecord => new StaffMemberRecord(
            id: $id,
            displayName: $name,
            personnelNumber: null,
            areaId: $areaId,
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 40.0,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 0.0,
            overtimeCarryoverMinutes: 0,
            azvDays: 0.0,
            regenerationDays: 0.0,
            sortOrder: $sort,
            isActive: true,
            qualification: StaffQualification::Fachkraft,
            isKeyHolder: true,
        );

        $members = [
            $makeStaff($staffA1, 'Anna A1', $areaA, 1),
            $makeStaff($staffA2, 'Berta A2', $areaA, 2),
            $makeStaff($staffB1, 'Clara B1', $areaB, 3),
        ];

        $eachAreaLateRule = new StaffingRuleRecord(
            id: 'rule-each-late',
            name: 'Spaetdienst je Bereich',
            areaId: null,
            weekdays: [1],
            shiftTypeId: null,
            startHour: 15,
            startMinute: 0,
            endHour: 17,
            endMinute: 30,
            minStaff: 1,
            minQualifiedAdults: 1,
            scopeMode: StaffingRuleScopeMode::EachArea,
        );

        // 1. StaffingCoverageEvaluator expands 1 each_area rule across 3 active areas independently
        $weekWithOnlyAreaA = new WeekScheduleRecord(10, [], [
            new EmployeeWeekRecord($staffA1, [1 => new DayEntryRecord(1, block1: new ShiftBlockRecord(9, 0, 17, 30))]),
        ]);
        $evaluator = new StaffingCoverageEvaluator();
        $report = $evaluator->evaluate(
            weekSchedule: $weekWithOnlyAreaA,
            staffMembers: $members,
            rules: [$eachAreaLateRule],
            areaNamesById: [
                $areaA->toString() => 'Alpha',
                $areaB->toString() => 'Beta',
                $areaC->toString() => 'Gamma',
            ],
            planningYear: 2026,
        );

        self::assertCount(3, $report->findings);
        self::assertSame(1, $report->optimalCount);
        self::assertSame(2, $report->violationCount);
        self::assertSame(CoverageStatus::Optimal, $report->findings[0]->status);
        self::assertSame('Alpha', $report->findings[0]->areaName);
        self::assertSame(CoverageStatus::Violation, $report->findings[1]->status);
        self::assertSame('Beta', $report->findings[1]->areaName);
        self::assertSame(CoverageStatus::Violation, $report->findings[2]->status);
        self::assertSame('Gamma', $report->findings[2]->areaName);

        // 2. AutoScheduleSolver enforces unified manual_range maxMust cap across prior weeks AND expands each_area
        $unifiedManualRule = new FairnessLimitRuleRecord(
            id: 'fl-manual-afternoon',
            targetMode: FairnessLimitTargetMode::ManualRange,
            period: RollingRulePeriod::days(30),
            startTime: '15:00',
            endTime: '17:30',
            weekdays: [1],
            maxMust: 1,
            maxShould: 1,
            label: 'Montag Nachmittag',
        );

        $config = new AutomationConfigRecord(
            shiftTypes: [
                new ShiftTypeRecord('st-fd', 'FD', 'Fruehdienst', 6, 15, 7, 30),
                new ShiftTypeRecord('st-sd', 'SD', 'Spaetdienst', 15, 0, 17, 30),
            ],
            staffingRules: [$eachAreaLateRule],
            fairnessPolicy: new FairnessPolicyRecord(
                lateShiftTypeCode: 'sd',
                limitRules: [$unifiedManualRule],
            ),
        );

        // Anna A1 already covered Monday 15:00-17:30 in KW 9 -> must be blocked by unified manual_range maxMust=1 in KW 10!
        $kw9 = new WeekScheduleRecord(9, [], [
            new EmployeeWeekRecord($staffA1, [1 => new DayEntryRecord(1, block1: new ShiftBlockRecord(9, 0, 17, 30))]),
        ]);

        $snapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: 'Kita Unified Fairness',
            facilityType: 'kita',
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [
                new FacilityAreaSummary($areaA, $facilityId, 'Alpha', 0),
                new FacilityAreaSummary($areaB, $facilityId, 'Beta', 1),
            ],
            staffMembers: $members,
            weeks: [$kw9],
            automationConfig: $config,
        );

        $solver = new AutoScheduleSolver();
        $result = $solver->solve(new AutoScheduleRequest(
            snapshot: $snapshot,
            fromWeek: 10,
            toWeek: 10,
        ));

        $kw10 = $result->weeks[0]->schedule;
        $byStaff = [];
        foreach ($kw10->employeeRows as $row) {
            $byStaff[$row->staffId->toString()] = $row->days[1]->block1 ?? null;
        }

        // In Area Alpha, Berta A2 MUST get the late shift (Anna A1 is blocked by manual_range maxMust=1)
        self::assertNotNull($byStaff[$staffA2->toString()]);
        self::assertSame(17, $byStaff[$staffA2->toString()]->endHour);
        self::assertSame(30, $byStaff[$staffA2->toString()]->endMinute);
        if ($byStaff[$staffA1->toString()] !== null) {
            self::assertLessThan(17 * 60 + 30, ($byStaff[$staffA1->toString()]->endHour * 60) + $byStaff[$staffA1->toString()]->endMinute);
        }

        // In Area Beta, Clara B1 MUST ALSO get a late shift because each_area expanded independently to Beta!
        self::assertNotNull($byStaff[$staffB1->toString()]);
        self::assertSame(17, $byStaff[$staffB1->toString()]->endHour);
        self::assertSame(30, $byStaff[$staffB1->toString()]->endMinute);
    }

    public function testCountMatchingWindowExactBoundariesBlocksAndSunday(): void
    {
        $staffId = StaffId::fromString('0195b6a0-0000-7000-8000-00000000b401');
        $staffKey = $staffId->toString();

        // 2026 KW 14: Mon 2026-03-30, Tue 2026-03-31, Sun 2026-04-05
        $weeksByYear = [
            2026 => [
                14 => new WeekScheduleRecord(14, [], [
                    new EmployeeWeekRecord($staffId, [
                        1 => new DayEntryRecord(
                            dayOfWeek: 1,
                            block1: new ShiftBlockRecord(8, 15, 11, 45),
                            block2: new ShiftBlockRecord(13, 20, 15, 40),
                            additionalBlocks: [
                                new ShiftBlockRecord(16, 10, 17, 35),
                                new ShiftBlockRecord(16, 0, 17, 45), // second overlapping block covering 16:10-17:35
                            ],
                        ),
                        // Sunday (day 7 = 2026-04-05)
                        7 => new DayEntryRecord(7, block1: new ShiftBlockRecord(9, 30, 13, 15)),
                    ]),
                ]),
            ],
        ];

        $evaluator = RollingShiftCountEvaluator::fromWeeksByYear(
            weeksByYear: $weeksByYear,
            lateWindowStart: 960,
            lateWindowEnd: 1050,
            earlyWindow: null,
            lateGapWindow: null,
        );

        // Unknown staff -> 0
        $monRef = new \DateTimeImmutable('2026-03-30', new \DateTimeZone('UTC'));
        $sunRef = new \DateTimeImmutable('2026-04-05', new \DateTimeZone('UTC'));
        self::assertSame(0, $evaluator->countMatchingWindow('unknown-staff', $sunRef, RollingRulePeriod::days(7), 570, 795));

        // Exact block1 boundaries (08:15 = 495 .. 11:45 = 705)
        self::assertSame(1, $evaluator->countMatchingWindow($staffKey, $monRef, RollingRulePeriod::days(1), 495, 705));
        self::assertSame(0, $evaluator->countMatchingWindow($staffKey, $monRef, RollingRulePeriod::days(1), 494, 705));
        self::assertSame(0, $evaluator->countMatchingWindow($staffKey, $monRef, RollingRulePeriod::days(1), 495, 706));

        // Exact block2 boundaries (13:20 = 800 .. 15:40 = 940)
        self::assertSame(1, $evaluator->countMatchingWindow($staffKey, $monRef, RollingRulePeriod::days(1), 800, 940));
        self::assertSame(0, $evaluator->countMatchingWindow($staffKey, $monRef, RollingRulePeriod::days(1), 799, 940));
        self::assertSame(0, $evaluator->countMatchingWindow($staffKey, $monRef, RollingRulePeriod::days(1), 800, 941));

        // Exact additionalBlocks boundaries & deduplication (two blocks cover 16:10-17:35 on same day -> count is 1, NOT 2!)
        self::assertSame(1, $evaluator->countMatchingWindow($staffKey, $monRef, RollingRulePeriod::days(1), 970, 1055));

        // Sunday (day 7) counted via weekday filter [7], excluded via [6]
        self::assertSame(1, $evaluator->countMatchingWindow($staffKey, $sunRef, RollingRulePeriod::days(7), 570, 795, [7]));
        self::assertSame(0, $evaluator->countMatchingWindow($staffKey, $sunRef, RollingRulePeriod::days(7), 570, 795, [6]));

        // Exact inclusive start & end boundaries + excludeReferenceDate flag
        // 7-day window ending Sun 2026-04-05 starts on Mon 2026-03-30 (exact start boundary!)
        self::assertSame(1, $evaluator->countMatchingWindow($staffKey, $sunRef, RollingRulePeriod::days(7), 495, 705, [1]));
        self::assertSame(0, $evaluator->countMatchingWindow($staffKey, $sunRef, RollingRulePeriod::days(6), 495, 705, [1]));
        self::assertSame(1, $evaluator->countMatchingWindow($staffKey, $sunRef, RollingRulePeriod::days(1), 570, 795, [7], excludeReferenceDate: false));
        self::assertSame(0, $evaluator->countMatchingWindow($staffKey, $sunRef, RollingRulePeriod::days(1), 570, 795, [7], excludeReferenceDate: true));

        // Direct recordShiftBlock exact boundary check (14:00 = 840 .. 17:30 = 1050)
        $evaluator->recordShiftBlock($staffKey, '2026-04-06', 840, 1050);
        $nextMonRef = new \DateTimeImmutable('2026-04-06', new \DateTimeZone('UTC'));
        self::assertSame(1, $evaluator->countMatchingWindow($staffKey, $nextMonRef, RollingRulePeriod::days(1), 840, 1050));
        self::assertSame(0, $evaluator->countMatchingWindow($staffKey, $nextMonRef, RollingRulePeriod::days(1), 839, 1050));
        self::assertSame(0, $evaluator->countMatchingWindow($staffKey, $nextMonRef, RollingRulePeriod::days(1), 840, 1051));
    }
}
