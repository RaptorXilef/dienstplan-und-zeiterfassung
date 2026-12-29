<?php

declare(strict_types=1);

namespace App\Tests\Unit\Automation;

use App\Automation\Domain\ApplyConflictMode;
use App\Automation\Domain\AutoSchedule\AutoScheduleRequest;
use App\Automation\Domain\AutoSchedule\AutoScheduleSolver;
use App\Contracts\Automation\AutoPlanningMode;
use App\Contracts\Automation\CoverageStatus;
use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityAreaSummary;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Workspace\AutomationConfigRecord;
use App\Contracts\Workspace\ContractPhaseRecord;
use App\Contracts\Workspace\DailyDistributionMode;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\DayEventRecord;
use App\Contracts\Workspace\EmployeeSchedulingProfileRecord;
use App\Contracts\Workspace\EmployeeShiftAllowanceRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\FairnessPolicyRecord;
use App\Contracts\Workspace\InactivePeriodRecord;
use App\Contracts\Workspace\InactivePeriodType;
use App\Contracts\Workspace\NonFacilityDayKind;
use App\Contracts\Workspace\NonFacilityDayMode;
use App\Contracts\Workspace\NonFacilityDayRuleRecord;
use App\Contracts\Workspace\PlanningCellState;
use App\Contracts\Workspace\RollingRotationRecord;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffingRuleRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\StaffQualification;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\FlextimeConfig;
use App\SharedKernel\Domain\FlextimeDayRule;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\TimeOfDay;
use App\ShiftPlanning\Domain\DailyShiftDraft;
use App\ShiftPlanning\Domain\EmployeeWeekDraft;
use App\ShiftPlanning\Domain\ShiftBlockInput;
use App\ShiftPlanning\Domain\ShiftValidator;
use PHPUnit\Framework\TestCase;

final class AutoScheduleSolverTest extends TestCase
{
    private AutoScheduleSolver $solver;

    protected function setUp(): void
    {
        $this->solver = new AutoScheduleSolver();
    }

    public function testKitaHortReferenceScenarioZeroViolationsAndAllEmployeeRulesRespected(): void
    {
        [$snapshot, $staffHId, $staffFId] = $this->buildKitaHort14StaffSnapshot();

        $result = $this->solver->solve(new AutoScheduleRequest(
            snapshot: $snapshot,
            fromWeek: 10,
            toWeek: 10,
            conflictMode: ApplyConflictMode::PreserveAbsencesAndExisting,
        ));

        self::assertCount(1, $result->weeks);
        $draftWeek = $result->weeks[0];
        $report = $draftWeek->coverageReport;

        // 0 hard staffing violations across Mo-Fr!
        self::assertSame(
            0,
            $report->violationCount,
            'Expected 0 hard violations, got: '.implode(' | ', $result->diagnostics->coverageExplanations),
        );

        // Verify exact headcount rules across Mo-Fr
        foreach ($report->findings as $finding) {
            if ($finding->ruleName === 'Fruehdienst') {
                self::assertSame(1, $finding->minObservedStaff);
                self::assertSame(1, $finding->maxObservedStaff);
                self::assertGreaterThanOrEqual(1, $finding->minObservedQualifiedAdults);
            } elseif ($finding->ruleName === 'Spaetschicht') {
                self::assertSame(3, $finding->minObservedStaff);
                self::assertSame(3, $finding->maxObservedStaff);
            } elseif ($finding->ruleName === 'Spaetdienst') {
                self::assertSame(2, $finding->minObservedStaff);
                self::assertSame(2, $finding->maxObservedStaff);
            }
        }

        // Index rows by staffId
        $rowsByStaff = [];
        foreach ($draftWeek->schedule->employeeRows as $row) {
            $rowsByStaff[$row->staffId->toString()] = $row;
        }

        // Verify Employee H: 25h/5d, late shift ONLY Tue/Thu, max 1x/week; otherwise 08:00-13:00
        self::assertArrayHasKey($staffHId->toString(), $rowsByStaff);
        $rowH = $rowsByStaff[$staffHId->toString()];
        $hLateDays = [];
        for ($d = 1; $d <= 5; ++$d) {
            self::assertArrayHasKey($d, $rowH->days);
            $block = $rowH->days[$d]->block1;
            self::assertNotNull($block);
            $start = ($block->startHour * 60) + $block->startMinute;
            $end = ($block->endHour * 60) + $block->endMinute;
            self::assertSame(300, $end - $start, 'Employee H must work 5h00 gross');

            if ($end >= 1050) {
                $hLateDays[] = $d;
                self::assertContains($d, [2, 4], 'Employee H may ONLY work late shift on Tue (2) or Thu (4)');
            } else {
                self::assertSame(480, $start, 'Employee H non-late shift must start at 08:00');
                self::assertSame(780, $end, 'Employee H non-late shift must end at 13:00');
            }
        }
        self::assertLessThanOrEqual(1, count($hLateDays), 'Employee H must have at most 1 late shift per week');

        // Verify Employee F: 30h/5d, gets Monday late shift (11:30-17:30) when available, max 1x late/week
        self::assertArrayHasKey($staffFId->toString(), $rowsByStaff);
        $rowF = $rowsByStaff[$staffFId->toString()];
        self::assertArrayHasKey(1, $rowF->days);
        $fMonBlock = $rowF->days[1]->block1;
        self::assertNotNull($fMonBlock);
        self::assertSame(11, $fMonBlock->startHour);
        self::assertSame(30, $fMonBlock->startMinute);
        self::assertSame(17, $fMonBlock->endHour);
        self::assertSame(30, $fMonBlock->endMinute);

        $fLateCount = 0;
        for ($d = 1; $d <= 5; ++$d) {
            $b = $rowF->days[$d]->block1;
            self::assertNotNull($b);
            $end = ($b->endHour * 60) + $b->endMinute;
            if ($end >= 1050) {
                ++$fLateCount;
            }
        }
        self::assertSame(1, $fLateCount);
        self::assertGreaterThanOrEqual(1, $result->diagnostics->preferencesFulfilled);
    }

    public function testFourWeekRollingFridayLateShiftFairnessPreventsRepeatWithinWindow(): void
    {
        [$snapshot] = $this->buildKitaHort14StaffSnapshot();

        $result = $this->solver->solve(new AutoScheduleRequest(
            snapshot: $snapshot,
            fromWeek: 1,
            toWeek: 4,
            conflictMode: ApplyConflictMode::PreserveAbsencesAndExisting,
        ));

        self::assertCount(4, $result->weeks);
        self::assertSame(0, $result->totalViolationCount());
        self::assertSame([], $result->diagnostics->fairnessWarnings);

        /** @var array<string, int> $fridayLateCounts */
        $fridayLateCounts = [];
        foreach ($result->weeks as $draftWeek) {
            $fridayLateThisWeek = 0;
            foreach ($draftWeek->schedule->employeeRows as $row) {
                $friday = $row->days[5] ?? null;
                if ($friday === null || $friday->block1 === null) {
                    continue;
                }
                $end = ($friday->block1->endHour * 60) + $friday->block1->endMinute;
                if ($end >= 1050) {
                    $key = $row->staffId->toString();
                    $fridayLateCounts[$key] = ($fridayLateCounts[$key] ?? 0) + 1;
                    ++$fridayLateThisWeek;
                }
            }
            self::assertSame(2, $fridayLateThisWeek, sprintf('KW %d must have exactly 2 Friday late staff', $draftWeek->weekNumber));
        }

        // Across 4 weeks (8 Friday late slots across 12+ eligible staff), NO employee may work Friday late > 1x!
        self::assertCount(8, $fridayLateCounts);
        foreach ($fridayLateCounts as $staffId => $count) {
            self::assertSame(1, $count, sprintf('Staff %s worked Friday late shift %d times in 4-week window', $staffId, $count));
        }
    }

    public function testAbsencesAndHolidaysAreStrictlyUntouchedEvenInOverwriteMode(): void
    {
        [$snapshot, $staffHId, $staffFId] = $this->buildKitaHort14StaffSnapshot();

        $seededWeek = new WeekScheduleRecord(
            weekNumber: 12,
            facilityDayNotices: [3 => 'Feiertag'],
            employeeRows: [
                new EmployeeWeekRecord($staffFId, [
                    1 => new DayEntryRecord(1, dayNote: 'Urlaub'),
                    2 => new DayEntryRecord(2, block1: new ShiftBlockRecord(7, 30, 13, 30)),
                ]),
                new EmployeeWeekRecord($staffHId, [
                    4 => new DayEntryRecord(4, dayNote: 'Krank'),
                ]),
            ],
        );

        $snapshotWithAbsences = $snapshot->withWeeks([$seededWeek]);

        $result = $this->solver->solve(new AutoScheduleRequest(
            snapshot: $snapshotWithAbsences,
            fromWeek: 12,
            toWeek: 12,
            conflictMode: ApplyConflictMode::PreserveAbsencesOnly,
        ));

        $week = $result->weeks[0]->schedule;
        self::assertSame('Feiertag', $week->facilityDayNotices[3] ?? null);
        self::assertGreaterThanOrEqual(2, $result->diagnostics->preservedAbsences);
        self::assertSame(1, $result->diagnostics->preservedHolidays);

        $rowsByStaff = [];
        foreach ($week->employeeRows as $row) {
            $rowsByStaff[$row->staffId->toString()] = $row;
        }

        // Wednesday (Feiertag): no staff should have a generated shift block
        foreach ($rowsByStaff as $row) {
            $wed = $row->days[3] ?? null;
            if ($wed !== null) {
                self::assertNull($wed->block1, 'No shifts may be generated on facility Feiertag');
            }
        }

        // Staff F Monday Urlaub untouched
        $fMon = $rowsByStaff[$staffFId->toString()]->days[1] ?? null;
        self::assertNotNull($fMon);
        self::assertSame('Urlaub', $fMon->dayNote);
        self::assertNull($fMon->block1);

        // Staff H Thursday Krank untouched
        $hThu = $rowsByStaff[$staffHId->toString()]->days[4] ?? null;
        self::assertNotNull($hThu);
        self::assertSame('Krank', $hThu->dayNote);
        self::assertNull($hThu->block1);
    }

    public function testStatutoryRestPeriod11hAdultsAnd12hMinorsIsEnforced(): void
    {
        $facilityId = FacilityId::fromString('0195b6a0-0000-7000-8000-000000000001');
        $adultLate = $this->makeStaff(
            id: '0195b6a0-0000-7000-8000-000000000501',
            displayName: 'Adult Late',
            areaId: null,
            isMinor: false,
            weeklyHours: 40.0,
            sortOrder: 1,
        );
        $adultFresh = $this->makeStaff(
            id: '0195b6a0-0000-7000-8000-000000000502',
            displayName: 'Adult Fresh',
            areaId: null,
            isMinor: false,
            weeklyHours: 40.0,
            sortOrder: 2,
        );
        $minorLate = $this->makeStaff(
            id: '0195b6a0-0000-7000-8000-000000000503',
            displayName: 'Minor Late',
            areaId: null,
            isMinor: true,
            weeklyHours: 25.0,
            sortOrder: 3,
            qualification: StaffQualification::Auszubildender,
            isKeyHolder: false,
        );

        // Adult Late ends Monday at 19:30 -> Tuesday 06:15 would only be 10h45 (< 11h!)
        // Minor Late ends Monday at 18:30 -> Tuesday 06:15 would only be 11h45 (< 12h!)
        $existingWeek = new WeekScheduleRecord(
            weekNumber: 5,
            employeeRows: [
                new EmployeeWeekRecord($adultLate->id, [
                    1 => new DayEntryRecord(1, block1: new ShiftBlockRecord(11, 0, 19, 30)),
                ]),
                new EmployeeWeekRecord($minorLate->id, [
                    1 => new DayEntryRecord(1, block1: new ShiftBlockRecord(13, 0, 18, 30)),
                ]),
            ],
        );

        $config = AutomationConfigRecord::withDefaultShiftTypes()
            ->withStaffingRules([
                new StaffingRuleRecord(
                    id: '0195b6a0-0000-7000-8000-000000002001',
                    name: 'Fruehdienst',
                    areaId: null,
                    weekdays: [2],
                    shiftTypeId: null,
                    startHour: 6,
                    startMinute: 15,
                    endHour: 7,
                    endMinute: 30,
                    minStaff: 1,
                    maxStaff: 1,
                    minQualifiedAdults: 1,
                ),
            ])
            ->withEmployeeProfiles([
                new EmployeeSchedulingProfileRecord(
                    staffId: $adultLate->id,
                    earliestStartHour: 6,
                    earliestStartMinute: 15,
                    latestEndHour: 19,
                    latestEndMinute: 30,
                ),
                new EmployeeSchedulingProfileRecord(
                    staffId: $minorLate->id,
                    earliestStartHour: 6,
                    earliestStartMinute: 15,
                    latestEndHour: 18,
                    latestEndMinute: 30,
                ),
            ])
            ->withFairnessPolicy(new FairnessPolicyRecord(enforceMinRestPeriod: true));

        $snapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: 'Ruhezeit Test',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [],
            staffMembers: [$adultLate, $adultFresh, $minorLate],
            weeks: [$existingWeek],
            automationConfig: $config,
        );

        $result = $this->solver->solve(new AutoScheduleRequest(
            snapshot: $snapshot,
            fromWeek: 5,
            toWeek: 5,
            conflictMode: ApplyConflictMode::PreserveAbsencesAndExisting,
        ));

        $rowsByStaff = [];
        foreach ($result->weeks[0]->schedule->employeeRows as $row) {
            $rowsByStaff[$row->staffId->toString()] = $row;
        }

        // Adult Fresh (not Adult Late) must cover Tuesday 06:15
        $freshTue = $rowsByStaff[$adultFresh->id->toString()]->days[2]->block1 ?? null;
        self::assertNotNull($freshTue);
        self::assertSame(6, $freshTue->startHour);
        self::assertSame(15, $freshTue->startMinute);

        // Adult Late Tuesday start must provide >= 11h (660m) rest from 19:30 -> start >= 06:30 (390m)
        $adultLateTue = $rowsByStaff[$adultLate->id->toString()]->days[2]->block1 ?? null;
        self::assertNotNull($adultLateTue);
        $adultRest = (1440 - 1170) + (($adultLateTue->startHour * 60) + $adultLateTue->startMinute);
        self::assertGreaterThanOrEqual(660, $adultRest);

        // Minor Late Tuesday start must provide >= 12h (720m) rest from 18:30 -> start >= 06:30 (390m)
        $minorLateTue = $rowsByStaff[$minorLate->id->toString()]->days[2]->block1 ?? null;
        self::assertNotNull($minorLateTue);
        $minorRest = (1440 - 1110) + (($minorLateTue->startHour * 60) + $minorLateTue->startMinute);
        self::assertGreaterThanOrEqual(720, $minorRest);
    }

    public function testSolverIsStrictlyDeterministicAcrossRepeatedRuns(): void
    {
        [$snapshot] = $this->buildKitaHort14StaffSnapshot();
        $request = new AutoScheduleRequest(
            snapshot: $snapshot,
            fromWeek: 10,
            toWeek: 11,
            conflictMode: ApplyConflictMode::PreserveAbsencesAndExisting,
        );

        $firstRun = $this->solver->solve($request);
        $secondRun = $this->solver->solve($request);

        self::assertEquals($firstRun, $secondRun);
        self::assertSame(0, $firstRun->totalViolationCount());
        self::assertSame(
            CoverageStatus::Optimal,
            $firstRun->overallStatus(),
            'Remaining explanations: '.implode(' | ', $firstRun->diagnostics->coverageExplanations),
        );
    }

    public function testEnforcesMonthlyShiftTypeLimitAcrossWeeksInSameMonth(): void
    {
        $facilityId = FacilityId::fromString('0195b6a0-0000-7000-8000-000000000901');
        $staffA = $this->makeStaff('0195b6a0-0000-7000-8000-000000000911', 'A Cap', null, false, 40.0, 1);
        $staffB = $this->makeStaff('0195b6a0-0000-7000-8000-000000000912', 'B Backup', null, false, 40.0, 2);

        $baseConfig = AutomationConfigRecord::withDefaultShiftTypes();
        $lateTypeId = $baseConfig->shiftTypes[4]->id; // Spaetdienst 16:30-17:30

        $config = $baseConfig
            ->withStaffingRules([
                new StaffingRuleRecord(
                    id: 'rule-late-mon',
                    name: 'Spaetdienst Montag',
                    areaId: null,
                    weekdays: [1],
                    shiftTypeId: $lateTypeId,
                    startHour: 16,
                    startMinute: 30,
                    endHour: 17,
                    endMinute: 30,
                    minStaff: 1,
                    maxStaff: 1,
                    minQualifiedAdults: 1,
                ),
            ])
            ->withEmployeeProfiles([
                new EmployeeSchedulingProfileRecord(
                    staffId: $staffA->id,
                    shiftAllowances: [
                        new EmployeeShiftAllowanceRecord(
                            shiftTypeId: $lateTypeId,
                            allowedWeekdays: [1, 2, 3, 4, 5],
                            preferredWeekdays: [1],
                            minPerWeek: 0,
                            targetPerWeek: 2,
                            maxPerWeek: 5,
                            maxPerMonth: 2,
                        ),
                    ],
                ),
            ])
            ->withFairnessPolicy(new FairnessPolicyRecord(
                defaultTargetLateShiftsPerWeek: 1,
                defaultMaxLateShiftsPerWeek: 5,
            ));

        // KW 6 of 2026 is Feb 2 - Feb 6, 2026: Staff A already worked 2 late shifts in February
        $kw6 = new WeekScheduleRecord(
            weekNumber: 6,
            employeeRows: [
                new EmployeeWeekRecord(
                    staffId: $staffA->id,
                    days: [
                        1 => new DayEntryRecord(1, block1: new ShiftBlockRecord(9, 0, 17, 30)),
                        2 => new DayEntryRecord(2, block1: new ShiftBlockRecord(9, 0, 17, 30)),
                    ],
                ),
            ],
        );

        $snapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: 'Monatslimit Test',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [],
            staffMembers: [$staffA, $staffB],
            weeks: [$kw6],
            automationConfig: $config,
        );

        // Solve KW 7 (Feb 9 - Feb 13, 2026): Staff A already has 2/2 late shifts in Feb -> Staff B must get Monday late shift
        $result = $this->solver->solve(new AutoScheduleRequest(
            snapshot: $snapshot,
            fromWeek: 7,
            toWeek: 7,
            conflictMode: ApplyConflictMode::PreserveAbsencesAndExisting,
        ));

        $rowsByStaff = [];
        foreach ($result->weeks[0]->schedule->employeeRows as $row) {
            $rowsByStaff[$row->staffId->toString()] = $row;
        }

        $staffAMon = $rowsByStaff[$staffA->id->toString()]->days[1]->block1 ?? null;
        $staffBMon = $rowsByStaff[$staffB->id->toString()]->days[1]->block1 ?? null;

        self::assertNotNull($staffBMon);
        self::assertSame(17, $staffBMon->endHour);
        self::assertSame(30, $staffBMon->endMinute);

        if ($staffAMon !== null) {
            self::assertLessThan(17 * 60 + 30, ($staffAMon->endHour * 60) + $staffAMon->endMinute);
        }

        // Now verify diagnostic warning when ONLY Staff A exists and hits the monthly cap
        $soloSnapshot = $snapshot->withStaffMembers([$staffA]);
        $soloResult = $this->solver->solve(new AutoScheduleRequest(
            snapshot: $soloSnapshot,
            fromWeek: 7,
            toWeek: 7,
            conflictMode: ApplyConflictMode::PreserveAbsencesAndExisting,
        ));

        self::assertNotEmpty($soloResult->diagnostics->fairnessWarnings);
        self::assertStringContainsString('Monats', implode(' ', $soloResult->diagnostics->fairnessWarnings));
    }

    public function testEnforcesWeekdayMonthlyLimitWhileAllowingOtherWeekdays(): void
    {
        $facilityId = FacilityId::fromString('0195b6a0-0000-7000-8000-000000000902');
        $staffA = $this->makeStaff('0195b6a0-0000-7000-8000-000000000921', 'A Montag-Cap', null, false, 40.0, 1);
        $staffB = $this->makeStaff('0195b6a0-0000-7000-8000-000000000922', 'B Kollege', null, false, 40.0, 2);

        $baseConfig = AutomationConfigRecord::withDefaultShiftTypes();
        $lateTypeId = $baseConfig->shiftTypes[4]->id; // Spaetdienst 16:30-17:30

        $config = $baseConfig
            ->withStaffingRules([
                new StaffingRuleRecord(
                    id: 'rule-late-mon-tue',
                    name: 'Spaetdienst Mo/Di',
                    areaId: null,
                    weekdays: [1, 2],
                    shiftTypeId: $lateTypeId,
                    startHour: 16,
                    startMinute: 30,
                    endHour: 17,
                    endMinute: 30,
                    minStaff: 1,
                    maxStaff: 1,
                    minQualifiedAdults: 1,
                ),
            ])
            ->withEmployeeProfiles([
                new EmployeeSchedulingProfileRecord(
                    staffId: $staffA->id,
                    shiftAllowances: [
                        new EmployeeShiftAllowanceRecord(
                            shiftTypeId: $lateTypeId,
                            allowedWeekdays: [1, 2, 3, 4, 5],
                            preferredWeekdays: [1, 2],
                            minPerWeek: 0,
                            targetPerWeek: 2,
                            maxPerWeek: 5,
                            maxPerMonth: 10,
                            maxPerWeekdayInMonth: [1 => 2],
                        ),
                    ],
                ),
                new EmployeeSchedulingProfileRecord(
                    staffId: $staffB->id,
                    shiftAllowances: [
                        new EmployeeShiftAllowanceRecord(
                            shiftTypeId: $lateTypeId,
                            allowedWeekdays: [1],
                            preferredWeekdays: [],
                            minPerWeek: 0,
                            targetPerWeek: 1,
                            maxPerWeek: 1,
                        ),
                    ],
                ),
            ])
            ->withFairnessPolicy(new FairnessPolicyRecord(
                defaultTargetLateShiftsPerWeek: 1,
                defaultMaxLateShiftsPerWeek: 5,
            ));

        // KW 6 (Mon Feb 2) & KW 7 (Mon Feb 9): Staff A already worked 2 Monday late shifts in February 2026
        $kw6 = new WeekScheduleRecord(
            weekNumber: 6,
            employeeRows: [
                new EmployeeWeekRecord(
                    staffId: $staffA->id,
                    days: [1 => new DayEntryRecord(1, block1: new ShiftBlockRecord(9, 0, 17, 30))],
                ),
            ],
        );
        $kw7 = new WeekScheduleRecord(
            weekNumber: 7,
            employeeRows: [
                new EmployeeWeekRecord(
                    staffId: $staffA->id,
                    days: [1 => new DayEntryRecord(1, block1: new ShiftBlockRecord(9, 0, 17, 30))],
                ),
            ],
        );

        $snapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: 'Wochentags-Monatslimit Test',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [],
            staffMembers: [$staffA, $staffB],
            weeks: [$kw6, $kw7],
            automationConfig: $config,
        );

        // Solve KW 8 (Mon Feb 16 & Tue Feb 17, 2026):
        // Staff A is blocked on Monday (2/2 Mondays in Feb), so Staff B takes Monday, while Staff A takes Tuesday!
        $result = $this->solver->solve(new AutoScheduleRequest(
            snapshot: $snapshot,
            fromWeek: 8,
            toWeek: 8,
            conflictMode: ApplyConflictMode::PreserveAbsencesAndExisting,
        ));

        $rowsByStaff = [];
        foreach ($result->weeks[0]->schedule->employeeRows as $row) {
            $rowsByStaff[$row->staffId->toString()] = $row;
        }

        $staffBMon = $rowsByStaff[$staffB->id->toString()]->days[1]->block1 ?? null;
        $staffAMon = $rowsByStaff[$staffA->id->toString()]->days[1]->block1 ?? null;
        $staffATue = $rowsByStaff[$staffA->id->toString()]->days[2]->block1 ?? null;

        self::assertNotNull($staffBMon);
        self::assertSame(17, $staffBMon->endHour);
        self::assertSame(30, $staffBMon->endMinute);

        if ($staffAMon !== null) {
            self::assertLessThan(17 * 60 + 30, ($staffAMon->endHour * 60) + $staffAMon->endMinute);
        }

        self::assertNotNull($staffATue);
        self::assertSame(17, $staffATue->endHour);
        self::assertSame(30, $staffATue->endMinute);
    }

    /**
     * Builds the realistic 3-area, 14-employee Kita/Hort reference scenario.
     *
     * @return array{0: WorkspaceSnapshot, 1: StaffId, 2: StaffId}
     */
    private function buildKitaHort14StaffSnapshot(): array
    {
        $facilityId = FacilityId::fromString('0195b6a0-0000-7000-8000-000000000001');
        $area1 = AreaId::fromString('0195b6a0-0000-7000-8000-000000000011');
        $area2 = AreaId::fromString('0195b6a0-0000-7000-8000-000000000012');
        $area3 = AreaId::fromString('0195b6a0-0000-7000-8000-000000000013');

        $areas = [
            new FacilityAreaSummary($area1, $facilityId, 'Gruppe 1', 1),
            new FacilityAreaSummary($area2, $facilityId, 'Gruppe 2', 2),
            new FacilityAreaSummary($area3, $facilityId, 'Gruppe 3', 3),
        ];

        $staff = [];
        // Gruppe 1: 4 staff (40h/5d)
        for ($i = 1; $i <= 4; ++$i) {
            $staff[] = $this->makeStaff(
                id: sprintf('0195b6a0-0000-7000-8000-00000000010%d', $i),
                displayName: sprintf('G1 MA %d', $i),
                areaId: $area1,
                isMinor: false,
                weeklyHours: 40.0,
                sortOrder: $i,
            );
        }

        // Gruppe 2: 5 staff (Employee H 25h, Employee F 30h, 3x 40h)
        $staffHId = StaffId::fromString('0195b6a0-0000-7000-8000-000000000201');
        $staffFId = StaffId::fromString('0195b6a0-0000-7000-8000-000000000202');

        $staff[] = $this->makeStaff(
            id: $staffHId->toString(),
            displayName: 'Mitarbeiterin H',
            areaId: $area2,
            isMinor: false,
            weeklyHours: 25.0,
            sortOrder: 5,
        );
        $staff[] = $this->makeStaff(
            id: $staffFId->toString(),
            displayName: 'Mitarbeiterin F',
            areaId: $area2,
            isMinor: false,
            weeklyHours: 30.0,
            sortOrder: 6,
        );
        for ($i = 3; $i <= 5; ++$i) {
            $staff[] = $this->makeStaff(
                id: sprintf('0195b6a0-0000-7000-8000-00000000020%d', $i),
                displayName: sprintf('G2 MA %d', $i),
                areaId: $area2,
                isMinor: false,
                weeklyHours: 40.0,
                sortOrder: 4 + $i,
            );
        }

        // Gruppe 3: 5 staff (40h/5d)
        for ($i = 1; $i <= 5; ++$i) {
            $staff[] = $this->makeStaff(
                id: sprintf('0195b6a0-0000-7000-8000-00000000030%d', $i),
                displayName: sprintf('G3 MA %d', $i),
                areaId: $area3,
                isMinor: false,
                weeklyHours: 40.0,
                sortOrder: 9 + $i,
            );
        }

        $baseConfig = AutomationConfigRecord::withDefaultShiftTypes();
        $earlyTypeId = $baseConfig->shiftTypes[0]->id; // FD 06:15-07:30
        $lateTypeId = $baseConfig->shiftTypes[4]->id;  // SD 16:30-17:30

        $rules = [
            new StaffingRuleRecord(
                id: '0195b6a0-0000-7000-8000-000000001001',
                name: 'Fruehdienst',
                areaId: null,
                weekdays: [1, 2, 3, 4, 5],
                shiftTypeId: $earlyTypeId,
                startHour: 6,
                startMinute: 15,
                endHour: 7,
                endMinute: 30,
                minStaff: 1,
                idealStaff: null,
                maxStaff: 1,
                minQualifiedAdults: 1,
                requireKeyHolder: true,
            ),
            new StaffingRuleRecord(
                id: '0195b6a0-0000-7000-8000-000000001002',
                name: 'Spaetschicht',
                areaId: null,
                weekdays: [1, 2, 3, 4, 5],
                shiftTypeId: $baseConfig->shiftTypes[3]->id,
                startHour: 16,
                startMinute: 0,
                endHour: 16,
                endMinute: 30,
                minStaff: 3,
                idealStaff: null,
                maxStaff: 3,
                minQualifiedAdults: 1,
            ),
            new StaffingRuleRecord(
                id: '0195b6a0-0000-7000-8000-000000001003',
                name: 'Spaetdienst',
                areaId: null,
                weekdays: [1, 2, 3, 4, 5],
                shiftTypeId: $lateTypeId,
                startHour: 16,
                startMinute: 30,
                endHour: 17,
                endMinute: 30,
                minStaff: 2,
                idealStaff: null,
                maxStaff: 2,
                minQualifiedAdults: 1,
                requireKeyHolder: true,
            ),
            // Area main hours 07:30-16:00 (min 2, minQualifiedAdults 1)
            new StaffingRuleRecord(
                id: '0195b6a0-0000-7000-8000-000000001011',
                name: 'Hauptzeit Gruppe 1',
                areaId: $area1,
                weekdays: [1, 2, 3, 4, 5],
                shiftTypeId: null,
                startHour: 7,
                startMinute: 30,
                endHour: 16,
                endMinute: 0,
                minStaff: 2,
                minQualifiedAdults: 1,
            ),
            new StaffingRuleRecord(
                id: '0195b6a0-0000-7000-8000-000000001012',
                name: 'Hauptzeit Gruppe 2',
                areaId: $area2,
                weekdays: [1, 2, 3, 4, 5],
                shiftTypeId: null,
                startHour: 7,
                startMinute: 30,
                endHour: 16,
                endMinute: 0,
                minStaff: 2,
                minQualifiedAdults: 1,
            ),
            new StaffingRuleRecord(
                id: '0195b6a0-0000-7000-8000-000000001013',
                name: 'Hauptzeit Gruppe 3',
                areaId: $area3,
                weekdays: [1, 2, 3, 4, 5],
                shiftTypeId: null,
                startHour: 7,
                startMinute: 30,
                endHour: 16,
                endMinute: 0,
                minStaff: 2,
                minQualifiedAdults: 1,
            ),
            // Core hours 09:00-14:00 (Area 1 min 2 ideal 3; Areas 2 & 3 min 2 ideal 4)
            new StaffingRuleRecord(
                id: '0195b6a0-0000-7000-8000-000000001021',
                name: 'Kernzeit Gruppe 1',
                areaId: $area1,
                weekdays: [1, 2, 3, 4, 5],
                shiftTypeId: null,
                startHour: 9,
                startMinute: 0,
                endHour: 14,
                endMinute: 0,
                minStaff: 2,
                idealStaff: 3,
                minQualifiedAdults: 1,
            ),
            new StaffingRuleRecord(
                id: '0195b6a0-0000-7000-8000-000000001022',
                name: 'Kernzeit Gruppe 2',
                areaId: $area2,
                weekdays: [1, 2, 3, 4, 5],
                shiftTypeId: null,
                startHour: 9,
                startMinute: 0,
                endHour: 14,
                endMinute: 0,
                minStaff: 2,
                idealStaff: 4,
                minQualifiedAdults: 1,
            ),
            new StaffingRuleRecord(
                id: '0195b6a0-0000-7000-8000-000000001023',
                name: 'Kernzeit Gruppe 3',
                areaId: $area3,
                weekdays: [1, 2, 3, 4, 5],
                shiftTypeId: null,
                startHour: 9,
                startMinute: 0,
                endHour: 14,
                endMinute: 0,
                minStaff: 2,
                idealStaff: 4,
                minQualifiedAdults: 1,
            ),
        ];

        $profiles = [
            // Employee H: 25h/5d (08:00-13:00), late shift allowed ONLY Tue/Thu, max 1x/week
            new EmployeeSchedulingProfileRecord(
                staffId: $staffHId,
                autoScheduleEnabled: true,
                allowedWeekdays: [1, 2, 3, 4, 5],
                earliestStartHour: 8,
                earliestStartMinute: 0,
                latestEndHour: 13,
                latestEndMinute: 0,
                preferredStartHour: 8,
                preferredStartMinute: 0,
                shiftAllowances: [
                    new EmployeeShiftAllowanceRecord(
                        shiftTypeId: $lateTypeId,
                        allowedWeekdays: [2, 4],
                        preferredWeekdays: [],
                        minPerWeek: 0,
                        targetPerWeek: 0,
                        maxPerWeek: 1,
                    ),
                ],
            ),
            // Employee F: 30h/5d (07:30-15:30), 1x/week late shift with Monday preference, optional 1x/week early shift
            new EmployeeSchedulingProfileRecord(
                staffId: $staffFId,
                autoScheduleEnabled: true,
                allowedWeekdays: [1, 2, 3, 4, 5],
                earliestStartHour: 7,
                earliestStartMinute: 30,
                latestEndHour: 15,
                latestEndMinute: 30,
                shiftAllowances: [
                    new EmployeeShiftAllowanceRecord(
                        shiftTypeId: $lateTypeId,
                        allowedWeekdays: [1, 2, 3, 4, 5],
                        preferredWeekdays: [1],
                        minPerWeek: 0,
                        targetPerWeek: 1,
                        maxPerWeek: 1,
                    ),
                    new EmployeeShiftAllowanceRecord(
                        shiftTypeId: $earlyTypeId,
                        allowedWeekdays: [1, 2, 3, 4, 5],
                        preferredWeekdays: [],
                        minPerWeek: 0,
                        targetPerWeek: 0,
                        maxPerWeek: 1,
                    ),
                ],
            ),
        ];

        $config = $baseConfig
            ->withStaffingRules($rules)
            ->withEmployeeProfiles($profiles)
            ->withFairnessPolicy(new FairnessPolicyRecord(
                defaultTargetLateShiftsPerWeek: 1,
                defaultMaxLateShiftsPerWeek: 2,
                maxFridayLateShiftsPerRollingWeeks: 1,
                fridayLateShiftRollingWindowWeeks: 4,
            ));

        $snapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: 'Referenz Kita & Hort',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: $areas,
            staffMembers: $staff,
            weeks: [],
            automationConfig: $config,
        );

        return [$snapshot, $staffHId, $staffFId];
    }

    public function testUneven32HourDistributionFlexiblePoolAndFixedAchieveExactWeeklyNet(): void
    {
        $facilityId = FacilityId::fromString('0195b6a0-0000-7000-8000-000000000090');
        $areaId = AreaId::fromString('0195b6a0-0000-7000-8000-000000000091');
        $fixedId = StaffId::fromString('0195b6a0-0000-7000-8000-000000000901');
        $poolId = StaffId::fromString('0195b6a0-0000-7000-8000-000000000902');

        $fixedStaff = new StaffMemberRecord(
            id: $fixedId,
            displayName: 'Fest 32h',
            personnelNumber: null,
            areaId: $areaId,
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 32.0,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 0.0,
            overtimeCarryoverMinutes: 0,
            azvDays: 0.0,
            regenerationDays: 0.0,
            sortOrder: 0,
            isActive: true,
            contractPhases: [
                new ContractPhaseRecord(
                    validFrom: '2027-01-01',
                    validTo: '2027-12-31',
                    weeklyHours: 32.0,
                    weeklyWorkDays: 5,
                    distributionMode: DailyDistributionMode::CustomFixed,
                    fixedWeekdayHours: [1 => 6.0, 2 => 6.0, 3 => 6.0, 4 => 6.0, 5 => 8.0],
                ),
            ],
        );

        $poolStaff = new StaffMemberRecord(
            id: $poolId,
            displayName: 'Pool 32h',
            personnelNumber: null,
            areaId: $areaId,
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 32.0,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 0.0,
            overtimeCarryoverMinutes: 0,
            azvDays: 0.0,
            regenerationDays: 0.0,
            sortOrder: 1,
            isActive: true,
            contractPhases: [
                new ContractPhaseRecord(
                    validFrom: '2027-01-01',
                    validTo: '2027-12-31',
                    weeklyHours: 32.0,
                    weeklyWorkDays: 5,
                    distributionMode: DailyDistributionMode::CustomFlexiblePool,
                    flexibleDailyHourPool: [6.0, 6.0, 6.0, 6.0, 8.0],
                ),
            ],
        );

        $rule = new StaffingRuleRecord(
            id: 'rule-core',
            name: 'Kernzeit',
            areaId: $areaId,
            weekdays: [1, 2, 3, 4, 5],
            shiftTypeId: null,
            startHour: 7,
            startMinute: 30,
            endHour: 17,
            endMinute: 0,
            minStaff: 1,
        );

        $snapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2027,
            facilityName: 'Kita Uneven',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [new FacilityAreaSummary($areaId, $facilityId, 'Gruppe 1', 0)],
            staffMembers: [$fixedStaff, $poolStaff],
            weeks: [],
            automationConfig: new AutomationConfigRecord(staffingRules: [$rule]),
        );

        $result = $this->solver->solve(new AutoScheduleRequest($snapshot, 10, 10, ApplyConflictMode::PreserveAbsencesOnly));
        $rows = [];
        foreach ($result->weeks[0]->schedule->employeeRows as $row) {
            $rows[$row->staffId->toString()] = $row;
        }

        // Fixed: Mon-Thu 6:00 (360m gross, 0m break), Fri 8:30 (510m gross, 30m break = 480m net) -> 1920m = 32h
        $fixedRow = $rows[$fixedId->toString()];
        $fixedGrossDurations = [];
        for ($d = 1; $d <= 5; ++$d) {
            $b = $fixedRow->days[$d]->block1;
            self::assertNotNull($b);
            $fixedGrossDurations[$d] = (($b->endHour * 60) + $b->endMinute) - (($b->startHour * 60) + $b->startMinute);
        }
        self::assertSame([1 => 360, 2 => 360, 3 => 360, 4 => 360, 5 => 510], $fixedGrossDurations);

        // Pool: exactly four 360m gross (6h net) days and one 510m gross (8h net + 30m break) day -> 32h net total!
        $poolRow = $rows[$poolId->toString()];
        $poolGrossDurations = [];
        for ($d = 1; $d <= 5; ++$d) {
            $b = $poolRow->days[$d]->block1;
            self::assertNotNull($b);
            $poolGrossDurations[] = (($b->endHour * 60) + $b->endMinute) - (($b->startHour * 60) + $b->startMinute);
        }
        sort($poolGrossDurations);
        self::assertSame([360, 360, 360, 360, 510], $poolGrossDurations);
    }

    public function testFlexibleFourDayWeekFixedAutoFromSelectionExternalItTagAndInactiveSkipping(): void
    {
        $facilityId = FacilityId::fromString('0195b6a0-0000-7000-8000-000000000095');
        $areaId = AreaId::fromString('0195b6a0-0000-7000-8000-000000000096');
        $fixedFreeId = StaffId::fromString('0195b6a0-0000-7000-8000-000000000911');
        $autoSelectionId = StaffId::fromString('0195b6a0-0000-7000-8000-000000000912');
        $itTagId = StaffId::fromString('0195b6a0-0000-7000-8000-000000000913');
        $elternzeitId = StaffId::fromString('0195b6a0-0000-7000-8000-000000000914');

        $fixedFree = new StaffMemberRecord(
            id: $fixedFreeId,
            displayName: 'Fest Mi Frei',
            personnelNumber: null,
            areaId: $areaId,
            isMinor: false,
            weeklyWorkDays: 4,
            weeklyHours: 32.0,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 0.0,
            overtimeCarryoverMinutes: 0,
            azvDays: 0.0,
            regenerationDays: 0.0,
            sortOrder: 0,
            isActive: true,
            nonFacilityDayRule: new NonFacilityDayRuleRecord(
                mode: NonFacilityDayMode::Fixed,
                kind: NonFacilityDayKind::Frei,
                label: 'Frei',
                fixedWeekdays: [3],
                daysPerWeek: 1,
            ),
        );

        $autoSelection = new StaffMemberRecord(
            id: $autoSelectionId,
            displayName: 'Auto Mi-Fr Frei',
            personnelNumber: null,
            areaId: $areaId,
            isMinor: false,
            weeklyWorkDays: 4,
            weeklyHours: 32.0,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 0.0,
            overtimeCarryoverMinutes: 0,
            azvDays: 0.0,
            regenerationDays: 0.0,
            sortOrder: 1,
            isActive: true,
            nonFacilityDayRule: new NonFacilityDayRuleRecord(
                mode: NonFacilityDayMode::AutoFromSelection,
                kind: NonFacilityDayKind::Frei,
                label: 'Frei',
                candidateWeekdays: [3, 4, 5],
                daysPerWeek: 1,
            ),
        );

        $itTagStaff = new StaffMemberRecord(
            id: $itTagId,
            displayName: 'IT Tag Fachkraft',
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
            sortOrder: 2,
            isActive: true,
            nonFacilityDayRule: new NonFacilityDayRuleRecord(
                mode: NonFacilityDayMode::Fixed,
                kind: NonFacilityDayKind::ExternalWorkDay,
                label: 'IT-Tag',
                externalWorkHours: 8.0,
                fixedWeekdays: [4],
                daysPerWeek: 1,
            ),
        );

        // KW 20 of 2027 is 2027-05-17..2027-05-21 -> covered by Elternzeit!
        $elternzeitStaff = new StaffMemberRecord(
            id: $elternzeitId,
            displayName: 'Elternzeit MA',
            personnelNumber: null,
            areaId: $areaId,
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 39.0,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 0.0,
            overtimeCarryoverMinutes: 0,
            azvDays: 0.0,
            regenerationDays: 0.0,
            sortOrder: 3,
            isActive: true,
            inactivePeriods: [
                new InactivePeriodRecord(InactivePeriodType::Elternzeit, '2027-05-01', '2027-08-31'),
            ],
        );

        $rule = new StaffingRuleRecord(
            id: 'rule-main',
            name: 'Gruppe',
            areaId: $areaId,
            weekdays: [1, 2, 3, 4, 5],
            shiftTypeId: null,
            startHour: 7,
            startMinute: 30,
            endHour: 17,
            endMinute: 0,
            minStaff: 1,
        );

        $snapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2027,
            facilityName: 'Kita Flex',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [new FacilityAreaSummary($areaId, $facilityId, 'Gruppe 1', 0)],
            staffMembers: [$fixedFree, $autoSelection, $itTagStaff, $elternzeitStaff],
            weeks: [],
            automationConfig: new AutomationConfigRecord(staffingRules: [$rule]),
        );

        $result = $this->solver->solve(new AutoScheduleRequest($snapshot, 20, 20, ApplyConflictMode::PreserveAbsencesOnly));
        $rows = [];
        foreach ($result->weeks[0]->schedule->employeeRows as $row) {
            $rows[$row->staffId->toString()] = $row;
        }

        // Fixed free: always Wed (3) is "Frei" without shift block; 4 other days have 8:30 gross (8h net + 30m break)
        $fixedRow = $rows[$fixedFreeId->toString()];
        self::assertSame('Frei', $fixedRow->days[3]->dayNote);
        self::assertNull($fixedRow->days[3]->block1);
        foreach ([1, 2, 4, 5] as $workDay) {
            self::assertNotNull($fixedRow->days[$workDay]->block1);
        }

        // AutoFromSelection (Wed/Thu/Fri): free day MUST be in [3, 4, 5], NEVER Mon (1) or Tue (2)
        $autoRow = $rows[$autoSelectionId->toString()];
        $autoFreeDays = [];
        for ($d = 1; $d <= 5; ++$d) {
            if (($autoRow->days[$d]->dayNote ?? null) === 'Frei') {
                $autoFreeDays[] = $d;
                self::assertNull($autoRow->days[$d]->block1);
            }
        }
        self::assertCount(1, $autoFreeDays);
        self::assertContains($autoFreeDays[0], [3, 4, 5]);
        self::assertNotNull($autoRow->days[1]->block1);
        self::assertNotNull($autoRow->days[2]->block1);

        // IT-Tag: Thu (4) has "IT-Tag" and NO facility shift block; Mon/Tue/Wed/Fri have 8:30 gross shifts
        $itRow = $rows[$itTagId->toString()];
        self::assertSame('IT-Tag', $itRow->days[4]->dayNote);
        self::assertNull($itRow->days[4]->block1);
        foreach ([1, 2, 3, 5] as $workDay) {
            self::assertNotNull($itRow->days[$workDay]->block1);
        }

        // Elternzeit employee MUST NOT be scheduled at all
        self::assertArrayNotHasKey($elternzeitId->toString(), $rows);
    }

    public function testSolverPreservesDayEventsAndCompensatesForMpaCoverageGap(): void
    {
        $facilityId = FacilityId::fromString('0195b6a0-0000-7000-8000-000000009001');
        $group1 = AreaId::fromString('0195b6a0-0000-7000-8000-000000009101');
        $staff1 = $this->makeStaff('0195b6a0-0000-7000-8000-000000009011', 'MA Eins', $group1, false, 40.0, 1);
        $staff2 = $this->makeStaff('0195b6a0-0000-7000-8000-000000009012', 'MA Zwei', $group1, false, 40.0, 2);

        $mpaEvent = new DayEventRecord(
            id: 'evt-mpa-solver',
            templateId: null,
            code: 'mpa',
            title: 'MPA',
            startHour: 10,
            startMinute: 0,
            endHour: 12,
            endMinute: 0,
            countsInGroupCoverage: false,
        );
        $talkEvent = new DayEventRecord(
            id: 'evt-talk-solver',
            templateId: null,
            code: 'elterngespraech',
            title: 'Elterngespraech',
            startHour: 14,
            startMinute: 0,
            endHour: 14,
            endMinute: 45,
            countsInGroupCoverage: false,
            privateNote: 'Initialen X.Y.',
        );

        $config = AutomationConfigRecord::withDefaultShiftTypes()->withStaffingRules([
            new StaffingRuleRecord(
                id: 'rule-g1-midday',
                name: 'Gruppe 1 Kernzeit',
                areaId: $group1,
                weekdays: [1],
                shiftTypeId: null,
                startHour: 10,
                startMinute: 0,
                endHour: 12,
                endMinute: 0,
                minStaff: 1,
                minQualifiedAdults: 1,
            ),
        ]);

        // Staff1 already has a shift on Mon 08:00-16:30 WITH MPA 10:00-12:00 (not counting in coverage!)
        // Staff2 has a pre-existing Elterngespraech 14:00-14:45 on Mon (no shift yet)
        $existingWeek = new WeekScheduleRecord(
            weekNumber: 10,
            employeeRows: [
                new EmployeeWeekRecord($staff1->id, [
                    1 => new DayEntryRecord(
                        dayOfWeek: 1,
                        block1: new ShiftBlockRecord(8, 0, 16, 30),
                        dayEvents: [$mpaEvent],
                    ),
                ]),
                new EmployeeWeekRecord($staff2->id, [
                    1 => new DayEntryRecord(
                        dayOfWeek: 1,
                        block1: null,
                        dayEvents: [$talkEvent],
                    ),
                ]),
            ],
        );

        $snapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: 'Kita Solver Events',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [new FacilityAreaSummary($group1, $facilityId, 'Gruppe 1', 1)],
            staffMembers: [$staff1, $staff2],
            weeks: [$existingWeek],
            automationConfig: $config,
        );

        $result = $this->solver->solve(new AutoScheduleRequest(
            snapshot: $snapshot,
            fromWeek: 10,
            toWeek: 10,
            conflictMode: ApplyConflictMode::PreserveAbsencesAndExisting,
        ));

        self::assertCount(1, $result->weeks);
        $draftWeek = $result->weeks[0];

        // Coverage for Mon 10:00-12:00 must be Optimal because Staff2 is scheduled to cover the MPA gap!
        self::assertSame(CoverageStatus::Optimal, $draftWeek->coverageReport->dayStatus(1));

        $rowsByStaff = [];
        foreach ($draftWeek->schedule->employeeRows as $row) {
            $rowsByStaff[$row->staffId->toString()] = $row;
        }

        // Both pre-existing events MUST be preserved cleanly
        self::assertCount(1, $rowsByStaff[$staff1->id->toString()]->days[1]->dayEvents);
        self::assertSame('evt-mpa-solver', $rowsByStaff[$staff1->id->toString()]->days[1]->dayEvents[0]->id);

        self::assertNotNull($rowsByStaff[$staff2->id->toString()]->days[1]->block1);
        self::assertCount(1, $rowsByStaff[$staff2->id->toString()]->days[1]->dayEvents);
        self::assertSame('evt-talk-solver', $rowsByStaff[$staff2->id->toString()]->days[1]->dayEvents[0]->id);
        self::assertSame('Initialen X.Y.', $rowsByStaff[$staff2->id->toString()]->days[1]->dayEvents[0]->privateNote);
    }

    public function testAutoSchedulerKeepsWeekendStrictlyManualByDefaultAndRespectsManualSundayRestPeriod(): void
    {
        $facilityId = FacilityId::fromString('0194a3b2-c4d5-7e8f-9a0b-00000012b001');
        $group1 = AreaId::fromString('0194a3b2-c4d5-7e8f-9a0b-00000012b011');

        $staff1 = $this->makeStaff('0194a3b2-c4d5-7e8f-9a0b-00000012b101', 'Clara Fest', $group1, false, 40.0, 1);
        $staff2 = $this->makeStaff('0194a3b2-c4d5-7e8f-9a0b-00000012b102', 'David Team', $group1, false, 40.0, 2);

        $baseConfig = AutomationConfigRecord::withDefaultShiftTypes();
        $config = $baseConfig
            ->withStaffingRules([
                new StaffingRuleRecord('rule-mofr', 'Kernzeit Mo-Fr', $group1, [1, 2, 3, 4, 5], null, 8, 0, 15, 0, 1, null, null, 1),
                new StaffingRuleRecord('rule-sat', 'Sommerfest Samstag', $group1, [6], null, 9, 0, 14, 0, 2, null, null, 1),
            ])
            ->withFairnessPolicy(new FairnessPolicyRecord(
                enforceMinRestPeriod: true,
                enforceMaxDailyWorkTime: true,
            ));

        // KW 9: Staff1 worked a manual Sunday evening shift ending 21:00 -> Monday KW 10 must start >= 08:00 (11h rest)!
        $week9 = new WeekScheduleRecord(
            weekNumber: 9,
            employeeRows: [
                new EmployeeWeekRecord($staff1->id, [
                    7 => new DayEntryRecord(7, block1: new ShiftBlockRecord(15, 0, 21, 0), dayNote: 'Elternabend Aufbau'),
                ]),
            ],
        );

        // KW 10: Staff1 already has a manual Saturday Sommerfest shift 09:00-14:00
        $week10 = new WeekScheduleRecord(
            weekNumber: 10,
            employeeRows: [
                new EmployeeWeekRecord($staff1->id, [
                    6 => new DayEntryRecord(6, block1: new ShiftBlockRecord(9, 0, 14, 0), dayNote: 'Kita Sommerfest'),
                ]),
            ],
        );

        $snapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: 'Kita Manual Weekend',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [new FacilityAreaSummary($group1, $facilityId, 'Gruppe 1', 1)],
            staffMembers: [$staff1, $staff2],
            weeks: [$week9, $week10],
            automationConfig: $config,
        );

        // Default includeWeekend = false MUST NOT schedule any new Saturday or Sunday shifts!
        $result = $this->solver->solve(new AutoScheduleRequest(
            snapshot: $snapshot,
            fromWeek: 10,
            toWeek: 10,
            conflictMode: ApplyConflictMode::PreserveAbsencesAndExisting,
        ));

        $rowsByStaff = [];
        foreach ($result->weeks[0]->schedule->employeeRows as $row) {
            $rowsByStaff[$row->staffId->toString()] = $row;
        }

        // Staff1's manual Saturday shift stays 100% intact
        self::assertArrayHasKey(6, $rowsByStaff[$staff1->id->toString()]->days);
        $staff1SatBlock = $rowsByStaff[$staff1->id->toString()]->days[6]->block1;
        self::assertNotNull($staff1SatBlock);
        self::assertSame(9, $staff1SatBlock->startHour);
        self::assertSame(14, $staff1SatBlock->endHour);
        self::assertSame('Kita Sommerfest', $rowsByStaff[$staff1->id->toString()]->days[6]->dayNote);

        // Staff1's Monday shift MUST respect 11h rest after KW 9 Sunday 21:00 -> start >= 08:00 (480 min)
        $staff1Mon = $rowsByStaff[$staff1->id->toString()]->days[1]->block1 ?? null;
        self::assertNotNull($staff1Mon);
        self::assertGreaterThanOrEqual(480, ($staff1Mon->startHour * 60) + $staff1Mon->startMinute);

        // Staff2 MUST NOT receive any automated Saturday or Sunday shift when includeWeekend = false!
        self::assertArrayNotHasKey(6, $rowsByStaff[$staff2->id->toString()]->days);
        self::assertArrayNotHasKey(7, $rowsByStaff[$staff2->id->toString()]->days);
    }

    public function testAutoSchedulerWithExplicitWeekendOptInPlansOpenWeekendRuleWithoutOverwritingManualWeekendShift(): void
    {
        $facilityId = FacilityId::fromString('0194a3b2-c4d5-7e8f-9a0b-00000012b002');
        $group1 = AreaId::fromString('0194a3b2-c4d5-7e8f-9a0b-00000012b012');

        $staff1 = $this->makeStaff('0194a3b2-c4d5-7e8f-9a0b-00000012b201', 'Elena Event', $group1, false, 40.0, 1);
        $staff2 = $this->makeStaff('0194a3b2-c4d5-7e8f-9a0b-00000012b202', 'Felix Event', $group1, false, 40.0, 2);

        $baseConfig = AutomationConfigRecord::withDefaultShiftTypes();
        $config = $baseConfig
            ->withStaffingRules([
                new StaffingRuleRecord('rule-mofr', 'Kernzeit Mo-Fr', $group1, [1, 2, 3, 4, 5], null, 8, 0, 15, 0, 1, null, null, 1),
                new StaffingRuleRecord('rule-sat', 'Sommerfest Samstag', $group1, [6], null, 9, 0, 14, 0, 2, null, null, 1),
            ])
            ->withEmployeeProfiles([
                // Staff2 works 4 weekdays Mo-Do so 1 contractual workday remains available for Saturday opt-in (S3-09)
                new EmployeeSchedulingProfileRecord($staff2->id, allowedWeekdays: [1, 2, 3, 4]),
            ])
            ->withFairnessPolicy(new FairnessPolicyRecord(
                enforceMinRestPeriod: true,
                enforceMaxDailyWorkTime: true,
            ));

        // Staff1 already has a manual Saturday shift 09:30-13:30 (must NOT be overwritten!)
        $week10 = new WeekScheduleRecord(
            weekNumber: 10,
            employeeRows: [
                new EmployeeWeekRecord($staff1->id, [
                    6 => new DayEntryRecord(6, block1: new ShiftBlockRecord(9, 30, 13, 30), dayNote: 'Manuell Fest'),
                ]),
            ],
        );

        $snapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: 'Kita OptIn Weekend',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [new FacilityAreaSummary($group1, $facilityId, 'Gruppe 1', 1)],
            staffMembers: [$staff1, $staff2],
            weeks: [$week10],
            automationConfig: $config,
        );

        $result = $this->solver->solve(new AutoScheduleRequest(
            snapshot: $snapshot,
            fromWeek: 10,
            toWeek: 10,
            conflictMode: ApplyConflictMode::PreserveAbsencesAndExisting,
            includeWeekend: true,
        ));

        $rowsByStaff = [];
        foreach ($result->weeks[0]->schedule->employeeRows as $row) {
            $rowsByStaff[$row->staffId->toString()] = $row;
        }

        // Staff1 manual Saturday shift preserved verbatim
        $staff1SatOptBlock = $rowsByStaff[$staff1->id->toString()]->days[6]->block1;
        self::assertNotNull($staff1SatOptBlock);
        self::assertSame(9, $staff1SatOptBlock->startHour);
        self::assertSame(30, $staff1SatOptBlock->startMinute);
        self::assertSame(13, $staff1SatOptBlock->endHour);
        self::assertSame(30, $staff1SatOptBlock->endMinute);

        // Staff2 IS automatically scheduled on Saturday to cover the explicit opt-in weekend rule
        self::assertArrayHasKey(6, $rowsByStaff[$staff2->id->toString()]->days);
        $staff2SatOptBlock = $rowsByStaff[$staff2->id->toString()]->days[6]->block1;
        self::assertNotNull($staff2SatOptBlock);
        self::assertSame(9, $staff2SatOptBlock->startHour);
        self::assertSame(14, $staff2SatOptBlock->endHour);
        self::assertTrue($rowsByStaff[$staff2->id->toString()]->days[6]->autoGenerated);
    }

    public function testVariationSeedProducesDistinctValidDeterministicSchedulesAndPreservesAllHardInvariants(): void
    {
        $facilityId = FacilityId::fromString('0195b6a0-0000-7000-8000-000000009801');
        $areaId = AreaId::fromString('0195b6a0-0000-7000-8000-000000009802');

        $staff1 = $this->makeStaff('0195b6a0-0000-7000-8000-000000009811', 'Anna Eins', $areaId, false, 40.0, 1);
        $staff2 = $this->makeStaff('0195b6a0-0000-7000-8000-000000009812', 'Berta Zwei', $areaId, false, 40.0, 2);
        $staff3 = $this->makeStaff('0195b6a0-0000-7000-8000-000000009813', 'Clara Drei', $areaId, false, 40.0, 3);

        $baseConfig = AutomationConfigRecord::withDefaultShiftTypes();
        $earlyTypeId = $baseConfig->shiftTypes[0]->id;
        $lateTypeId = $baseConfig->shiftTypes[4]->id;

        $config = $baseConfig
            ->withStaffingRules([
                new StaffingRuleRecord('rule-var-early', 'Fruehdienst', null, [1, 2, 3, 4, 5], $earlyTypeId, 6, 15, 7, 30, 1, null, 1, 1, true),
                new StaffingRuleRecord('rule-var-core', 'Kernzeit', $areaId, [1, 2, 3, 4, 5], null, 8, 30, 14, 0, 2, null, null, 2, false),
                new StaffingRuleRecord('rule-var-late', 'Spaetdienst', null, [1, 2, 3, 4, 5], $lateTypeId, 16, 30, 17, 30, 1, null, 1, 1, true),
            ])
            ->withFairnessPolicy(new FairnessPolicyRecord(
                defaultTargetLateShiftsPerWeek: 1,
                defaultMaxLateShiftsPerWeek: 2,
                maxFridayLateShiftsPerRollingWeeks: 1,
                fridayLateShiftRollingWindowWeeks: 4,
                enforceMinRestPeriod: true,
                enforceMaxDailyWorkTime: true,
            ));

        // Pre-existing manual shifts: Staff 1 Monday (07:30-16:00) + Staff 1 Saturday (09:00-13:00)
        $existingWeek = new WeekScheduleRecord(
            weekNumber: 12,
            employeeRows: [
                new EmployeeWeekRecord(
                    staffId: $staff1->id,
                    days: [
                        1 => new DayEntryRecord(
                            dayOfWeek: 1,
                            block1: new ShiftBlockRecord(7, 30, 16, 0),
                            autoGenerated: false,
                        ),
                        6 => new DayEntryRecord(
                            dayOfWeek: 6,
                            block1: new ShiftBlockRecord(9, 0, 13, 0),
                            autoGenerated: false,
                        ),
                    ],
                ),
            ],
        );

        $snapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: 'Kita Variation Test',
            facilityType: FacilityType::Kita->value,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [new FacilityAreaSummary($areaId, $facilityId, 'Gruppe A', 1)],
            staffMembers: [$staff1, $staff2, $staff3],
            weeks: [$existingWeek],
            automationConfig: $config,
        );

        $validator = new ShiftValidator();
        $knownNames = [$staff1->displayName, $staff2->displayName, $staff3->displayName];
        $signaturesBySeed = [];

        foreach ([0, 1, 2, 3] as $seed) {
            $result = $this->solver->solve(new AutoScheduleRequest(
                snapshot: $snapshot,
                fromWeek: 12,
                toWeek: 12,
                conflictMode: ApplyConflictMode::PreserveAbsencesAndExisting,
                includeWeekend: false,
                variationSeed: $seed,
            ));

            self::assertSame($seed, $result->variationSeed);
            $draftWeek = $result->weeks[0];
            self::assertSame(
                0,
                $draftWeek->coverageReport->violationCount,
                sprintf('Seed %d produced coverage violations: %s', $seed, implode(' | ', $result->diagnostics->coverageExplanations)),
            );

            $rowsByStaff = [];
            foreach ($draftWeek->schedule->employeeRows as $row) {
                $rowsByStaff[$row->staffId->toString()] = $row;
            }

            // Hard invariant 1: Staff 1 manual Monday & Saturday shifts untouched and autoGenerated === false
            $s1Mon = $rowsByStaff[$staff1->id->toString()]->days[1];
            self::assertFalse($s1Mon->autoGenerated);
            self::assertNotNull($s1Mon->block1);
            self::assertSame('07:30-16:00', sprintf('%02d:%02d-%02d:%02d', $s1Mon->block1->startHour, $s1Mon->block1->startMinute, $s1Mon->block1->endHour, $s1Mon->block1->endMinute));

            $s1Sat = $rowsByStaff[$staff1->id->toString()]->days[6];
            self::assertFalse($s1Sat->autoGenerated);
            self::assertNotNull($s1Sat->block1);
            self::assertSame('09:00-13:00', sprintf('%02d:%02d-%02d:%02d', $s1Sat->block1->startHour, $s1Sat->block1->startMinute, $s1Sat->block1->endHour, $s1Sat->block1->endMinute));

            // Hard invariant 2: Zero automated weekend shifts when includeWeekend = false
            self::assertArrayNotHasKey(7, $rowsByStaff[$staff1->id->toString()]->days);
            self::assertArrayNotHasKey(6, $rowsByStaff[$staff2->id->toString()]->days);
            self::assertArrayNotHasKey(7, $rowsByStaff[$staff2->id->toString()]->days);
            self::assertArrayNotHasKey(6, $rowsByStaff[$staff3->id->toString()]->days);
            self::assertArrayNotHasKey(7, $rowsByStaff[$staff3->id->toString()]->days);

            // Hard invariant 3: All newly generated cells have autoGenerated === true and 0 ArbZG/rest errors
            $sigParts = [];
            foreach ([$staff1, $staff2, $staff3] as $member) {
                $memberRow = $rowsByStaff[$member->id->toString()];
                $draftDays = [];
                for ($d = 1; $d <= 7; ++$d) {
                    $dayEntry = $memberRow->days[$d] ?? null;
                    if ($dayEntry !== null && $dayEntry->block1 !== null) {
                        $b = $dayEntry->block1;
                        $draftDays[] = new DailyShiftDraft(
                            firstBlock: new ShiftBlockInput(
                                start: new TimeOfDay($b->startHour, $b->startMinute),
                                end: new TimeOfDay($b->endHour, $b->endMinute),
                            ),
                        );
                        $sigParts[] = sprintf('%s:%d:%02d:%02d-%02d:%02d', $member->displayName, $d, $b->startHour, $b->startMinute, $b->endHour, $b->endMinute);

                        $isManualSeedCell = $member->id->equals($staff1->id) && ($d === 1 || $d === 6);
                        self::assertSame(!$isManualSeedCell, $dayEntry->autoGenerated);
                    } else {
                        $draftDays[] = new DailyShiftDraft();
                    }
                }

                $validation = $validator->validate(
                    draft: new EmployeeWeekDraft($member->displayName, $draftDays),
                    knownEmployeeNames: $knownNames,
                );
                self::assertTrue(
                    $validation->isValid(),
                    sprintf('Seed %d failed ArbZG/rest validation for %s', $seed, $member->displayName),
                );
            }

            $signaturesBySeed[$seed] = implode('|', $sigParts);
        }

        // At least 2 genuinely distinct valid schedules across seeds 0..3
        self::assertGreaterThanOrEqual(
            2,
            count(array_unique($signaturesBySeed)),
            'Expected variationSeed 0..3 to produce at least 2 distinct valid schedules.',
        );

        // Determinism: running the exact same variationSeed=2 again yields the exact same output
        $repeatResult = $this->solver->solve(new AutoScheduleRequest(
            snapshot: $snapshot,
            fromWeek: 12,
            toWeek: 12,
            conflictMode: ApplyConflictMode::PreserveAbsencesAndExisting,
            includeWeekend: false,
            variationSeed: 2,
        ));
        $repeatParts = [];
        $repeatRows = [];
        foreach ($repeatResult->weeks[0]->schedule->employeeRows as $row) {
            $repeatRows[$row->staffId->toString()] = $row;
        }
        foreach ([$staff1, $staff2, $staff3] as $member) {
            for ($d = 1; $d <= 7; ++$d) {
                $b = $repeatRows[$member->id->toString()]->days[$d]->block1 ?? null;
                if ($b !== null) {
                    $repeatParts[] = sprintf('%s:%d:%02d:%02d-%02d:%02d', $member->displayName, $d, $b->startHour, $b->startMinute, $b->endHour, $b->endMinute);
                }
            }
        }
        self::assertSame($signaturesBySeed[2], implode('|', $repeatParts));
    }

    public function testReplaceAutoGeneratedReplacesOnlyAutoCellsWhileStrictlyProtectingManualShifts(): void
    {
        $facilityId = FacilityId::fromString('0195b6a0-0000-7000-8000-000000009901');
        $areaId = AreaId::fromString('0195b6a0-0000-7000-8000-000000009902');

        $staff1 = $this->makeStaff('0195b6a0-0000-7000-8000-000000009911', 'Anna Manual', $areaId, false, 40.0, 1);
        $staff2 = $this->makeStaff('0195b6a0-0000-7000-8000-000000009912', 'Berta Auto', $areaId, false, 40.0, 2);

        $baseConfig = AutomationConfigRecord::withDefaultShiftTypes();
        $config = $baseConfig->withStaffingRules([
            new StaffingRuleRecord('rule-rep-early', 'Fruehdienst', null, [1, 2, 3, 4, 5], $baseConfig->shiftTypes[0]->id, 6, 15, 7, 30, 1, null, 1, 1, true),
            new StaffingRuleRecord('rule-rep-late', 'Spaetdienst', null, [1, 2, 3, 4, 5], $baseConfig->shiftTypes[4]->id, 16, 30, 17, 30, 1, null, 1, 1, true),
        ]);

        // Staff 1 has manual Mon + manually edited Tue (autoGenerated=false), plus old auto-generated Wed-Fri (autoGenerated=true)
        $existingWeek = new WeekScheduleRecord(
            weekNumber: 14,
            employeeRows: [
                new EmployeeWeekRecord(
                    staffId: $staff1->id,
                    days: [
                        1 => new DayEntryRecord(1, new ShiftBlockRecord(7, 30, 16, 0), autoGenerated: false),
                        2 => new DayEntryRecord(2, new ShiftBlockRecord(8, 30, 17, 0), autoGenerated: false),
                        3 => new DayEntryRecord(3, new ShiftBlockRecord(6, 15, 14, 45), autoGenerated: true),
                        4 => new DayEntryRecord(4, new ShiftBlockRecord(6, 15, 14, 45), autoGenerated: true),
                        5 => new DayEntryRecord(5, new ShiftBlockRecord(6, 15, 14, 45), autoGenerated: true),
                    ],
                ),
            ],
        );

        $snapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: 'Kita Replace Auto',
            facilityType: FacilityType::Kita->value,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [new FacilityAreaSummary($areaId, $facilityId, 'Gruppe A', 1)],
            staffMembers: [$staff1, $staff2],
            weeks: [$existingWeek],
            automationConfig: $config,
        );

        $result = $this->solver->solve(new AutoScheduleRequest(
            snapshot: $snapshot,
            fromWeek: 14,
            toWeek: 14,
            conflictMode: ApplyConflictMode::PreserveAbsencesAndExisting,
            includeWeekend: false,
            variationSeed: 1,
            replaceAutoGenerated: true,
        ));

        self::assertSame(2, $result->diagnostics->preservedExistingShifts);
        self::assertGreaterThan(0, $result->diagnostics->assignedShifts);

        $rowsByStaff = [];
        foreach ($result->weeks[0]->schedule->employeeRows as $row) {
            $rowsByStaff[$row->staffId->toString()] = $row;
        }

        // Manual Mon & Tue stay 100% untouched with autoGenerated === false
        $mon = $rowsByStaff[$staff1->id->toString()]->days[1];
        self::assertFalse($mon->autoGenerated);
        self::assertNotNull($mon->block1);
        self::assertSame(7, $mon->block1->startHour);
        self::assertSame(30, $mon->block1->startMinute);

        $tue = $rowsByStaff[$staff1->id->toString()]->days[2];
        self::assertFalse($tue->autoGenerated);
        self::assertNotNull($tue->block1);
        self::assertSame(8, $tue->block1->startHour);
        self::assertSame(30, $tue->block1->startMinute);

        // Wed-Fri were re-generated with autoGenerated === true
        self::assertTrue($rowsByStaff[$staff1->id->toString()]->days[3]->autoGenerated);
        self::assertTrue($rowsByStaff[$staff2->id->toString()]->days[1]->autoGenerated);
    }

    public function testFullFlextimeNeverScheduledAndHybridFlextimePlacesFixedAndOptimalFlexibleRules(): void
    {
        $facilityId = FacilityId::fromString('0195b6a0-0000-7000-8000-000000009901');
        $areaId = AreaId::fromString('0195b6a0-0000-7000-8000-000000009902');

        // 1. FullFlextime staff (must NEVER be scheduled into Kita shifts)
        $fullFlex = new StaffMemberRecord(
            id: StaffId::fromString('0195b6a0-0000-7000-8000-000000009911'),
            displayName: 'Leitung Voll-Gleitzeit',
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
            sortOrder: 1,
            isActive: true,
            qualification: StaffQualification::Fachkraft,
            isKeyHolder: true,
            flextimeConfig: FlextimeConfig::fullFlextime(),
        );

        // 2. HybridFlextime staff: fixed Mi -> IT + 1 flexible day from [Di, Mi, Do] -> Homeoffice
        $hybrid = new StaffMemberRecord(
            id: StaffId::fromString('0195b6a0-0000-7000-8000-000000009912'),
            displayName: 'Hybrid Kraft',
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
            sortOrder: 2,
            isActive: true,
            qualification: StaffQualification::Fachkraft,
            isKeyHolder: true,
            flextimeConfig: FlextimeConfig::hybrid([
                FlextimeDayRule::fixed('rule-it', 3, 'IT'),
                FlextimeDayRule::flexible('rule-ho', [2, 3, 4], 1, 'Homeoffice'),
            ]),
        );

        // 3. Two regular peers: peer1 has U (Urlaub) on Tuesday so Thursday has higher staffing surplus!
        $peer1 = $this->makeStaff('0195b6a0-0000-7000-8000-000000009913', 'Peer Eins', $areaId, false, 40.0, 3);
        $peer2 = $this->makeStaff('0195b6a0-0000-7000-8000-000000009914', 'Peer Zwei', $areaId, false, 40.0, 4);

        $config = AutomationConfigRecord::withDefaultShiftTypes()
            ->withStaffingRules([
                new StaffingRuleRecord('rule-flex-core', 'Kernzeit', $areaId, [1, 2, 3, 4, 5], null, 8, 30, 14, 0, 2, null, null, 2, false),
            ]);

        // Existing week: peer1 has U on Tuesday (so Tuesday has 1 peer vs Thursday having 2 peers),
        // AND hybrid has a protected manual shift on Monday (08:00-16:30)
        $existingWeek = new WeekScheduleRecord(
            weekNumber: 14,
            employeeRows: [
                new EmployeeWeekRecord(
                    staffId: $peer1->id,
                    days: [
                        2 => new DayEntryRecord(dayOfWeek: 2, dayNote: 'U'),
                    ],
                ),
                new EmployeeWeekRecord(
                    staffId: $hybrid->id,
                    days: [
                        1 => new DayEntryRecord(
                            dayOfWeek: 1,
                            block1: new ShiftBlockRecord(8, 0, 16, 30),
                            autoGenerated: false,
                        ),
                    ],
                ),
            ],
        );

        $snapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: 'Kita Flextime Solver',
            facilityType: FacilityType::Kita->value,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [new FacilityAreaSummary($areaId, $facilityId, 'Gruppe A', 1)],
            staffMembers: [$fullFlex, $hybrid, $peer1, $peer2],
            weeks: [$existingWeek],
            automationConfig: $config,
        );

        $result = $this->solver->solve(new AutoScheduleRequest(
            snapshot: $snapshot,
            fromWeek: 14,
            toWeek: 14,
            conflictMode: ApplyConflictMode::PreserveAbsencesAndExisting,
            variationSeed: 0,
        ));

        $draftWeek = $result->weeks[0];
        $rowsByStaff = [];
        foreach ($draftWeek->schedule->employeeRows as $row) {
            $rowsByStaff[$row->staffId->toString()] = $row;
        }

        // FullFlextime employee NEVER receives any shift blocks
        $fullFlexRow = $rowsByStaff[$fullFlex->id->toString()] ?? null;
        if ($fullFlexRow !== null) {
            foreach ($fullFlexRow->days as $dayEntry) {
                self::assertNull($dayEntry->block1, 'FullFlextime employee must never be scheduled into a shift.');
            }
        }

        // Hybrid employee checks
        $hybridRow = $rowsByStaff[$hybrid->id->toString()];
        // Mon: Protected manual shift untouched
        self::assertFalse($hybridRow->days[1]->autoGenerated);
        self::assertFalse($hybridRow->days[1]->isFlextimeDay);
        self::assertNotNull($hybridRow->days[1]->block1);
        self::assertSame(8, $hybridRow->days[1]->block1->startHour);

        // Wed: Fixed flextime rule locked -> IT, no shift block, autoGenerated = true
        self::assertTrue($hybridRow->days[3]->isFlextimeDay);
        self::assertSame('IT', $hybridRow->days[3]->flextimeLabel);
        self::assertNull($hybridRow->days[3]->block1);
        self::assertTrue($hybridRow->days[3]->autoGenerated);

        // Thu (surplus = 2 peers) picked over Tue (peer1 on U -> surplus = 1 peer) for Homeoffice!
        self::assertTrue($hybridRow->days[4]->isFlextimeDay);
        self::assertSame('Homeoffice', $hybridRow->days[4]->flextimeLabel);
        self::assertNull($hybridRow->days[4]->block1);
        self::assertTrue($hybridRow->days[4]->autoGenerated);

        // Tue and Fri: Normal Kita shifts scheduled (total 3 shift days + 2 flextime days = 5 contractual days!)
        self::assertNotNull($hybridRow->days[2]->block1);
        self::assertFalse($hybridRow->days[2]->isFlextimeDay);
        self::assertNotNull($hybridRow->days[5]->block1);
        self::assertFalse($hybridRow->days[5]->isFlextimeDay);

        // Coverage report has 0 hard violations (and flextime cells were NOT counted toward coverage!)
        self::assertSame(0, $draftWeek->coverageReport->violationCount);
    }

    public function testVariationSeedDeterministicallyProducesDistinctValidSolutionsWhileProtectingManualAndPinnedCells(): void
    {
        $facilityId = FacilityId::fromString('0195b6a0-0000-7000-8000-000000009501');
        $areaId = AreaId::fromString('0195b6a0-0000-7000-8000-000000009511');
        $staffA = $this->makeStaff('0195b6a0-0000-7000-8000-000000009521', 'Anna', $areaId, false, 40.0, 1);
        $staffB = $this->makeStaff('0195b6a0-0000-7000-8000-000000009522', 'Berta', $areaId, false, 40.0, 2);
        $staffC = $this->makeStaff('0195b6a0-0000-7000-8000-000000009523', 'Clara', $areaId, false, 40.0, 3);

        $config = AutomationConfigRecord::withDefaultShiftTypes()->withStaffingRules([
            new StaffingRuleRecord('r-seed-fd', 'Fruehdienst', null, [1, 2, 3, 4, 5], '01950000-0000-7000-8000-000000000001', 6, 15, 7, 30, 1, null, 1, 1, true),
            new StaffingRuleRecord('r-seed-sd', 'Spaetdienst', null, [1, 2, 3, 4, 5], '01950000-0000-7000-8000-000000000005', 16, 30, 17, 30, 1, null, 1, 1, true),
        ]);

        // Staff A Mon is manual, Staff B Tue is pinned -> BOTH must stay 100% untouched across all seeds!
        $existingWeek = new WeekScheduleRecord(
            weekNumber: 12,
            employeeRows: [
                new EmployeeWeekRecord($staffA->id, [
                    1 => new DayEntryRecord(1, block1: new ShiftBlockRecord(8, 0, 16, 30), autoGenerated: false, planningState: PlanningCellState::Manual),
                ]),
                new EmployeeWeekRecord($staffB->id, [
                    2 => new DayEntryRecord(2, block1: new ShiftBlockRecord(7, 45, 16, 15), autoGenerated: false, planningState: PlanningCellState::Pinned),
                ]),
            ],
        );

        $snapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: 'Kita Seed Test',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [new FacilityAreaSummary($areaId, $facilityId, 'Gruppe 1', 0)],
            staffMembers: [$staffA, $staffB, $staffC],
            weeks: [$existingWeek],
            automationConfig: $config,
        );

        $serializeWeek = static function (WeekScheduleRecord $week): string {
            $lines = [];
            foreach ($week->employeeRows as $row) {
                foreach ($row->days as $day => $entry) {
                    $b = $entry->block1;
                    $lines[] = sprintf(
                        '%s|%d|%s|%s',
                        $row->staffId->toString(),
                        $day,
                        $b !== null ? sprintf('%02d:%02d-%02d:%02d', $b->startHour, $b->startMinute, $b->endHour, $b->endMinute) : '-',
                        $entry->planningState->value,
                    );
                }
            }
            sort($lines);

            return implode("\n", $lines);
        };

        $run0a = $this->solver->solve(new AutoScheduleRequest($snapshot, 12, 12, ApplyConflictMode::PreserveAbsencesAndExisting, [], false, 0, true));
        $run0b = $this->solver->solve(new AutoScheduleRequest($snapshot, 12, 12, ApplyConflictMode::PreserveAbsencesAndExisting, [], false, 0, true));
        self::assertSame($serializeWeek($run0a->weeks[0]->schedule), $serializeWeek($run0b->weeks[0]->schedule));

        $sig0 = $serializeWeek($run0a->weeks[0]->schedule);
        $foundDistinct = false;
        for ($seed = 1; $seed <= 5; ++$seed) {
            $runSeed = $this->solver->solve(new AutoScheduleRequest($snapshot, 12, 12, ApplyConflictMode::PreserveAbsencesAndExisting, [], false, $seed, true));
            self::assertSame(0, $runSeed->weeks[0]->coverageReport->violationCount);

            $rowsById = [];
            foreach ($runSeed->weeks[0]->schedule->employeeRows as $row) {
                $rowsById[$row->staffId->toString()] = $row;
            }
            // Manual and Pinned cells NEVER overwritten!
            self::assertSame(8, $rowsById[$staffA->id->toString()]->days[1]->block1?->startHour);
            self::assertSame(PlanningCellState::Manual, $rowsById[$staffA->id->toString()]->days[1]->planningState);
            self::assertSame(7, $rowsById[$staffB->id->toString()]->days[2]->block1?->startHour);
            self::assertSame(45, $rowsById[$staffB->id->toString()]->days[2]->block1->startMinute);
            self::assertSame(PlanningCellState::Pinned, $rowsById[$staffB->id->toString()]->days[2]->planningState);

            if ($serializeWeek($runSeed->weeks[0]->schedule) !== $sig0) {
                $foundDistinct = true;
            }
        }
        self::assertTrue($foundDistinct, 'Deterministic variationSeed should yield at least one distinct valid alternative across seeds 1..5.');
    }

    public function testRollingRosterModeRotatesWeeklySkipsAbsentAndProtectsManualAndPinnedWithoutDoublePunishment(): void
    {
        $facilityId = FacilityId::fromString('0195b6a0-0000-7000-8000-000000009601');
        $areaId = AreaId::fromString('0195b6a0-0000-7000-8000-000000009611');
        $staffA = $this->makeStaff('0195b6a0-0000-7000-8000-000000009621', 'Anna', $areaId, false, 40.0, 1);
        $staffB = $this->makeStaff('0195b6a0-0000-7000-8000-000000009622', 'Berta', $areaId, false, 40.0, 2);
        $staffC = $this->makeStaff('0195b6a0-0000-7000-8000-000000009623', 'Clara', $areaId, false, 40.0, 3);

        $baseConfig = AutomationConfigRecord::withDefaultShiftTypes();
        $track = new RollingRotationRecord(
            id: 'rot-fd-track',
            name: 'Fruehdienst-Rotation',
            shiftTypeId: $baseConfig->shiftTypes[0]->id,
            weekdays: [1, 2],
            startHour: 6,
            startMinute: 15,
            endHour: 7,
            endMinute: 30,
            dayNote: 'FD-Track',
            participantStaffIds: [$staffA->id, $staffB->id, $staffC->id],
            anchorWeek: 20,
            rotationIntervalWeeks: 1,
            isActive: true,
            anchorYear: 2026,
        );

        $config = $baseConfig
            ->withStaffingRules([
                new StaffingRuleRecord('r-roll-fd', 'Fruehdienst', null, [1, 2, 3, 4, 5], $baseConfig->shiftTypes[0]->id, 6, 15, 7, 30, 1, null, 2, 1, true),
            ])
            ->withRollingRotations([$track]);

        // KW 20: Anna is on Urlaub on Monday (must skip Anna -> Berta wins!), and Anna has a Pinned shift 09:00-17:30 on Tuesday (must NOT be overwritten -> skip Anna -> Berta wins!)
        $week20 = new WeekScheduleRecord(
            weekNumber: 20,
            employeeRows: [
                new EmployeeWeekRecord($staffA->id, [
                    1 => new DayEntryRecord(1, dayNote: 'Urlaub'),
                    2 => new DayEntryRecord(2, block1: new ShiftBlockRecord(9, 0, 17, 30), autoGenerated: false, planningState: PlanningCellState::Pinned),
                ]),
            ],
        );

        $snapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: 'Kita Rolling',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [new FacilityAreaSummary($areaId, $facilityId, 'Gruppe 1', 0)],
            staffMembers: [$staffA, $staffB, $staffC],
            weeks: [$week20],
            automationConfig: $config,
        );

        $result = $this->solver->solve(new AutoScheduleRequest(
            snapshot: $snapshot,
            fromWeek: 20,
            toWeek: 22,
            conflictMode: ApplyConflictMode::PreserveAbsencesAndExisting,
            planningMode: AutoPlanningMode::Rolling,
        ));

        self::assertCount(3, $result->weeks);

        // KW 20: Anna Mon = Urlaub untouched, Anna Tue = Pinned 09:00-17:30 untouched; Berta received Mon & Tue early track shifts!
        $kw20Rows = [];
        foreach ($result->weeks[0]->schedule->employeeRows as $row) {
            $kw20Rows[$row->staffId->toString()] = $row;
        }
        self::assertSame('Urlaub', $kw20Rows[$staffA->id->toString()]->days[1]->dayNote);
        self::assertSame(9, $kw20Rows[$staffA->id->toString()]->days[2]->block1?->startHour);
        self::assertSame(PlanningCellState::Pinned, $kw20Rows[$staffA->id->toString()]->days[2]->planningState);
        self::assertSame(6, $kw20Rows[$staffB->id->toString()]->days[1]->block1?->startHour);
        self::assertSame(15, $kw20Rows[$staffB->id->toString()]->days[1]->block1->startMinute);
        self::assertSame('FD-Track', $kw20Rows[$staffB->id->toString()]->days[1]->dayNote);
        self::assertSame(6, $kw20Rows[$staffB->id->toString()]->days[2]->block1?->startHour);

        // Diagnostic infoNotes explain both skips clearly
        self::assertNotEmpty($result->diagnostics->infoNotes);
        $joinedNotes = implode("\n", $result->diagnostics->infoNotes);
        self::assertStringContainsString('Anna uebersprungen (Urlaub) -> Berta zugeteilt', $joinedNotes);
        self::assertStringContainsString('Anna uebersprungen (bereits manuell/fixiert belegt) -> Berta zugeteilt', $joinedNotes);

        // KW 21: Fair progression -> Berta is primary on Mon & Tue
        $kw21Rows = [];
        foreach ($result->weeks[1]->schedule->employeeRows as $row) {
            $kw21Rows[$row->staffId->toString()] = $row;
        }
        self::assertSame('FD-Track', $kw21Rows[$staffB->id->toString()]->days[1]->dayNote);
        self::assertSame(6, $kw21Rows[$staffB->id->toString()]->days[1]->block1?->startHour);

        // KW 22: Fair progression -> Clara is primary on Mon & Tue
        $kw22Rows = [];
        foreach ($result->weeks[2]->schedule->employeeRows as $row) {
            $kw22Rows[$row->staffId->toString()] = $row;
        }
        self::assertSame('FD-Track', $kw22Rows[$staffC->id->toString()]->days[1]->dayNote);
        self::assertSame(6, $kw22Rows[$staffC->id->toString()]->days[1]->block1?->startHour);

        // Rolling mode with zero active tracks falls back cleanly to rules with calm infoNote
        $emptyTrackSnapshot = $snapshot->withAutomationConfig($config->withRollingRotations([]));
        $fallbackRes = $this->solver->solve(new AutoScheduleRequest(
            snapshot: $emptyTrackSnapshot,
            fromWeek: 21,
            toWeek: 21,
            planningMode: AutoPlanningMode::Rolling,
        ));
        self::assertContains(
            'Keine aktiven Rotations-Bahnen konfiguriert - Planung erfolgte nach Regelwerk.',
            $fallbackRes->diagnostics->infoNotes,
        );
    }

    public function testTotalSickLeaveWaveEmitsClearDsgvoSafeShortfallDiagnosticWithoutIllegalAssignments(): void
    {
        $facilityId = FacilityId::fromString('0195b6a0-0000-7000-8000-000000009701');
        $areaId = AreaId::fromString('0195b6a0-0000-7000-8000-000000009711');
        $staffA = $this->makeStaff('0195b6a0-0000-7000-8000-000000009721', 'Anna Beispiel', $areaId, false, 40.0, 1);
        $staffB = $this->makeStaff('0195b6a0-0000-7000-8000-000000009722', 'Berta Muster', $areaId, false, 40.0, 2);
        $staffC = $this->makeStaff('0195b6a0-0000-7000-8000-000000009723', 'Clara Test', $areaId, false, 40.0, 3);

        $baseConfig = AutomationConfigRecord::withDefaultShiftTypes();
        $config = $baseConfig->withStaffingRules([
            new StaffingRuleRecord('r-sick-fd', 'Fruehdienst', null, [2], $baseConfig->shiftTypes[0]->id, 6, 15, 7, 30, 1, null, 2, 1, true),
        ]);

        // All 3 staff are sick on Tuesday (including sensitive free-text note after '|')
        $existingWeek = new WeekScheduleRecord(
            weekNumber: 14,
            employeeRows: [
                new EmployeeWeekRecord($staffA->id, [2 => new DayEntryRecord(2, dayNote: 'Krank')]),
                new EmployeeWeekRecord($staffB->id, [2 => new DayEntryRecord(2, dayNote: 'Krank | Grippe')]),
                new EmployeeWeekRecord($staffC->id, [2 => new DayEntryRecord(2, dayNote: 'Kindkrank')]),
            ],
        );

        $snapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: 'Kita Krankheitswelle',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [new FacilityAreaSummary($areaId, $facilityId, 'Gruppe 1', 0)],
            staffMembers: [$staffA, $staffB, $staffC],
            weeks: [$existingWeek],
            automationConfig: $config,
        );

        $result = $this->solver->solve(new AutoScheduleRequest(
            snapshot: $snapshot,
            fromWeek: 14,
            toWeek: 14,
            conflictMode: ApplyConflictMode::PreserveAbsencesAndExisting,
        ));

        self::assertCount(1, $result->weeks);
        $draftWeek = $result->weeks[0];
        self::assertSame(1, $draftWeek->coverageReport->violationCount);
        self::assertSame(0, $draftWeek->coverageReport->findings[0]->minObservedStaff);

        // Zero illegal Tuesday assignments; all sick-leave notes untouched
        $rowsById = [];
        foreach ($draftWeek->schedule->employeeRows as $row) {
            $rowsById[$row->staffId->toString()] = $row;
        }
        self::assertNull($rowsById[$staffA->id->toString()]->days[2]->block1);
        self::assertSame('Krank', $rowsById[$staffA->id->toString()]->days[2]->dayNote);
        self::assertNull($rowsById[$staffB->id->toString()]->days[2]->block1);
        self::assertSame('Krank | Grippe', $rowsById[$staffB->id->toString()]->days[2]->dayNote);
        self::assertNull($rowsById[$staffC->id->toString()]->days[2]->block1);
        self::assertSame('Kindkrank', $rowsById[$staffC->id->toString()]->days[2]->dayNote);

        // Concise, DSGVO-safe German shortfall diagnostic in infoNotes
        self::assertContains(
            'Di Fruehdienst (0/1 besetzt): Muss-Besetzung nicht vollstaendig erfuellbar - keine weiteren konfliktfreien Mitarbeitenden verfuegbar (3 abwesend/gesperrt).',
            $result->diagnostics->infoNotes,
        );
        $joined = implode("\n", $result->diagnostics->infoNotes);
        self::assertStringNotContainsString('Krank', $joined);
        self::assertStringNotContainsString('Grippe', $joined);
        self::assertStringNotContainsString('Kindkrank', $joined);
        self::assertStringNotContainsString('Anna Beispiel', $joined);
    }

    public function testPartialShortageWithMixedBlockersSchedulesEligibleStaffAndEmitsAccurateBreakdown(): void
    {
        $facilityId = FacilityId::fromString('0195b6a0-0000-7000-8000-000000009731');
        $areaId = AreaId::fromString('0195b6a0-0000-7000-8000-000000009741');
        $staffEligible = $this->makeStaff('0195b6a0-0000-7000-8000-000000009751', 'Anna Frei', $areaId, false, 40.0, 1);
        $staffSick = $this->makeStaff('0195b6a0-0000-7000-8000-000000009752', 'Berta Krank', $areaId, false, 40.0, 2);
        $staffRest = $this->makeStaff('0195b6a0-0000-7000-8000-000000009753', 'Clara Ruhe', $areaId, false, 40.0, 3);
        $staffMust = $this->makeStaff('0195b6a0-0000-7000-8000-000000009754', 'Dora Regel', $areaId, false, 40.0, 4);

        $baseConfig = AutomationConfigRecord::withDefaultShiftTypes();
        $earlyShiftTypeId = $baseConfig->shiftTypes[0]->id;

        $mustExcludedProfile = new EmployeeSchedulingProfileRecord(
            staffId: $staffMust->id,
            earliestStartHour: 6,
            earliestStartMinute: 15,
            latestEndHour: 17,
            latestEndMinute: 30,
            shiftAllowances: [
                new EmployeeShiftAllowanceRecord(
                    shiftTypeId: $earlyShiftTypeId,
                    minPerWeek: 0,
                    targetPerWeek: 0,
                    maxPerWeek: 0,
                    allowedWeekdays: [],
                ),
            ],
        );

        $config = $baseConfig
            ->withStaffingRules([
                new StaffingRuleRecord('r-mixed-fd', 'Fruehdienst', null, [2], $earlyShiftTypeId, 6, 15, 7, 30, 2, null, 3, 1, true),
            ])
            ->withEmployeeProfiles([$mustExcludedProfile]);

        // Berta is sick on Tue; Clara ended Mon at 19:30 -> Tue 06:15 has only 10h45 (< 11h rest!)
        $existingWeek = new WeekScheduleRecord(
            weekNumber: 15,
            employeeRows: [
                new EmployeeWeekRecord($staffSick->id, [
                    2 => new DayEntryRecord(2, dayNote: 'Krank | Diagnose Geheim'),
                ]),
                new EmployeeWeekRecord($staffRest->id, [
                    1 => new DayEntryRecord(1, block1: new ShiftBlockRecord(11, 0, 19, 30), autoGenerated: false, planningState: PlanningCellState::Manual),
                ]),
            ],
        );

        $snapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: 'Kita Mischkonflikt',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [new FacilityAreaSummary($areaId, $facilityId, 'Gruppe 1', 0)],
            staffMembers: [$staffEligible, $staffSick, $staffRest, $staffMust],
            weeks: [$existingWeek],
            automationConfig: $config,
        );

        $result = $this->solver->solve(new AutoScheduleRequest(
            snapshot: $snapshot,
            fromWeek: 15,
            toWeek: 15,
            conflictMode: ApplyConflictMode::PreserveAbsencesAndExisting,
        ));

        $draftWeek = $result->weeks[0];
        $rowsById = [];
        foreach ($draftWeek->schedule->employeeRows as $row) {
            $rowsById[$row->staffId->toString()] = $row;
        }

        // Best-effort: the 1 eligible employee IS scheduled for Tuesday Fruehdienst (06:15)
        $eligibleTue = $rowsById[$staffEligible->id->toString()]->days[2] ?? null;
        self::assertNotNull($eligibleTue?->block1);
        self::assertSame(6, $eligibleTue->block1->startHour);
        self::assertSame(15, $eligibleTue->block1->startMinute);

        // Sick employee untouched; rest-blocked employee never starts before 06:30; Must-excluded never gets Fruehdienst
        self::assertNull($rowsById[$staffSick->id->toString()]->days[2]->block1);
        $restTue = $rowsById[$staffRest->id->toString()]->days[2] ?? null;
        if ($restTue?->block1 !== null) {
            self::assertGreaterThanOrEqual(390, ($restTue->block1->startHour * 60) + $restTue->block1->startMinute, 'Rest-blocked staff must never start before 06:30 (11h rest).');
        }
        $mustTue = $rowsById[$staffMust->id->toString()]->days[2] ?? null;
        if ($mustTue?->block1 !== null) {
            self::assertGreaterThan(375, ($mustTue->block1->startHour * 60) + $mustTue->block1->startMinute, 'Must-excluded staff must never cover Fruehdienst 06:15.');
        }

        // Exact 1/2 shortfall and neutral DSGVO-safe cause breakdown
        self::assertSame(1, $draftWeek->coverageReport->findings[0]->minObservedStaff);
        self::assertContains(
            'Di Fruehdienst (1/2 besetzt): Muss-Besetzung nicht vollstaendig erfuellbar - keine weiteren konfliktfreien Mitarbeitenden verfuegbar (1 abwesend/gesperrt, 1 Ruhezeit < 11 h, 1 Muss-Regel/Limit).',
            $result->diagnostics->infoNotes,
        );
        $joined = implode("\n", $result->diagnostics->infoNotes);
        self::assertStringNotContainsString('Diagnose', $joined);
        self::assertStringNotContainsString('Geheim', $joined);
        self::assertStringNotContainsString('Krank', $joined);
    }

    public function testManualAndPinnedShiftsPreservedDuringShortageWithAccurateDiagnostic(): void
    {
        $facilityId = FacilityId::fromString('0195b6a0-0000-7000-8000-000000009761');
        $areaId = AreaId::fromString('0195b6a0-0000-7000-8000-000000009771');
        $staffManual = $this->makeStaff('0195b6a0-0000-7000-8000-000000009781', 'Anna Manual', $areaId, false, 40.0, 1);
        $staffPinned = $this->makeStaff('0195b6a0-0000-7000-8000-000000009782', 'Berta Pinned', $areaId, false, 40.0, 2);
        $staffSick = $this->makeStaff('0195b6a0-0000-7000-8000-000000009783', 'Clara Krank', $areaId, false, 40.0, 3);

        $baseConfig = AutomationConfigRecord::withDefaultShiftTypes();
        $config = $baseConfig->withStaffingRules([
            new StaffingRuleRecord('r-prot-fd', 'Fruehdienst', null, [2], $baseConfig->shiftTypes[0]->id, 6, 15, 7, 30, 1, null, 2, 1, true),
        ]);

        $existingWeek = new WeekScheduleRecord(
            weekNumber: 16,
            employeeRows: [
                new EmployeeWeekRecord($staffManual->id, [
                    2 => new DayEntryRecord(2, block1: new ShiftBlockRecord(9, 0, 17, 30), autoGenerated: false, planningState: PlanningCellState::Manual),
                ]),
                new EmployeeWeekRecord($staffPinned->id, [
                    2 => new DayEntryRecord(2, block1: new ShiftBlockRecord(9, 30, 18, 0), autoGenerated: false, planningState: PlanningCellState::Pinned),
                ]),
                new EmployeeWeekRecord($staffSick->id, [
                    2 => new DayEntryRecord(2, dayNote: 'Krank'),
                ]),
            ],
        );

        $snapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: 'Kita Schutztest',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [new FacilityAreaSummary($areaId, $facilityId, 'Gruppe 1', 0)],
            staffMembers: [$staffManual, $staffPinned, $staffSick],
            weeks: [$existingWeek],
            automationConfig: $config,
        );

        $result = $this->solver->solve(new AutoScheduleRequest(
            snapshot: $snapshot,
            fromWeek: 16,
            toWeek: 16,
            conflictMode: ApplyConflictMode::PreserveAbsencesAndExisting,
            replaceAutoGenerated: true,
        ));

        $rowsById = [];
        foreach ($result->weeks[0]->schedule->employeeRows as $row) {
            $rowsById[$row->staffId->toString()] = $row;
        }

        // Manual & Pinned cells remained 100% untouched even though Fruehdienst is 0/1!
        self::assertSame(9, $rowsById[$staffManual->id->toString()]->days[2]->block1?->startHour);
        self::assertSame(0, $rowsById[$staffManual->id->toString()]->days[2]->block1->startMinute);
        self::assertSame(PlanningCellState::Manual, $rowsById[$staffManual->id->toString()]->days[2]->planningState);

        self::assertSame(9, $rowsById[$staffPinned->id->toString()]->days[2]->block1?->startHour);
        self::assertSame(30, $rowsById[$staffPinned->id->toString()]->days[2]->block1->startMinute);
        self::assertSame(PlanningCellState::Pinned, $rowsById[$staffPinned->id->toString()]->days[2]->planningState);

        self::assertNull($rowsById[$staffSick->id->toString()]->days[2]->block1);
        self::assertSame('Krank', $rowsById[$staffSick->id->toString()]->days[2]->dayNote);

        self::assertContains(
            'Di Fruehdienst (0/1 besetzt): Muss-Besetzung nicht vollstaendig erfuellbar - keine weiteren konfliktfreien Mitarbeitenden verfuegbar (1 abwesend/gesperrt, 2 bereits eingeteilt).',
            $result->diagnostics->infoNotes,
        );
    }

    public function testRollingRosterTotalUnavailabilityTerminatesCleanlyWithDsgvoSafeDiagnostics(): void
    {
        $facilityId = FacilityId::fromString('0195b6a0-0000-7000-8000-000000009791');
        $areaId = AreaId::fromString('0195b6a0-0000-7000-8000-000000009801');
        $staffA = $this->makeStaff('0195b6a0-0000-7000-8000-000000009811', 'Anna Nord', $areaId, false, 40.0, 1);
        $staffB = new StaffMemberRecord(
            id: StaffId::fromString('0195b6a0-0000-7000-8000-000000009812'),
            displayName: 'Berta Abordnung',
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
            sortOrder: 2,
            isActive: true,
            qualification: StaffQualification::Fachkraft,
            isKeyHolder: true,
            inactivePeriods: [
                new InactivePeriodRecord(InactivePeriodType::Elternzeit, '2026-05-11', '2026-05-17', 'Abordnung'),
            ],
        );

        $baseConfig = AutomationConfigRecord::withDefaultShiftTypes();
        $track = new RollingRotationRecord(
            id: 'rot-unavail-fd',
            name: 'Fruehdienst-Rotation',
            shiftTypeId: $baseConfig->shiftTypes[0]->id,
            weekdays: [1],
            startHour: 6,
            startMinute: 15,
            endHour: 7,
            endMinute: 30,
            dayNote: 'FD-Track',
            participantStaffIds: [$staffA->id, $staffB->id],
            anchorWeek: 20,
            rotationIntervalWeeks: 1,
            isActive: true,
            anchorYear: 2026,
        );

        $config = $baseConfig
            ->withStaffingRules([
                new StaffingRuleRecord('r-roll-unavail-fd', 'Fruehdienst', null, [1], $baseConfig->shiftTypes[0]->id, 6, 15, 7, 30, 1, null, 2, 1, true),
            ])
            ->withRollingRotations([$track]);

        // KW 20 (2026-05-11..17): Anna sick with sensitive note, Berta inactive/seconded
        $existingWeek = new WeekScheduleRecord(
            weekNumber: 20,
            employeeRows: [
                new EmployeeWeekRecord($staffA->id, [
                    1 => new DayEntryRecord(1, dayNote: 'Krank | Magen-Darm'),
                ]),
            ],
        );

        $snapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: 'Kita Rolling Ausfall',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [new FacilityAreaSummary($areaId, $facilityId, 'Gruppe 1', 0)],
            staffMembers: [$staffA, $staffB],
            weeks: [$existingWeek],
            automationConfig: $config,
        );

        $result = $this->solver->solve(new AutoScheduleRequest(
            snapshot: $snapshot,
            fromWeek: 20,
            toWeek: 20,
            conflictMode: ApplyConflictMode::PreserveAbsencesAndExisting,
            planningMode: AutoPlanningMode::Rolling,
        ));

        self::assertCount(1, $result->weeks);
        self::assertSame(1, $result->weeks[0]->coverageReport->violationCount);
        self::assertSame(0, $result->weeks[0]->coverageReport->findings[0]->minObservedStaff);

        $joined = implode("\n", $result->diagnostics->infoNotes);
        self::assertStringContainsString('Fruehdienst-Rotation (KW 20 Mo): Keine geeignete Person verfuegbar', $joined);
        self::assertContains(
            'Mo Fruehdienst (0/1 besetzt): Muss-Besetzung nicht vollstaendig erfuellbar - keine weiteren konfliktfreien Mitarbeitenden verfuegbar (2 abwesend/gesperrt).',
            $result->diagnostics->infoNotes,
        );
        // Strict DSGVO check: neither rolling notes nor shortfall notes leak sick reasons
        self::assertStringNotContainsString('Krank', $joined);
        self::assertStringNotContainsString('Magen-Darm', $joined);
    }

    private function makeStaff(
        string $id,
        string $displayName,
        ?AreaId $areaId,
        bool $isMinor,
        float $weeklyHours,
        int $sortOrder,
        StaffQualification $qualification = StaffQualification::Fachkraft,
        bool $isKeyHolder = true,
    ): StaffMemberRecord {
        return new StaffMemberRecord(
            id: StaffId::fromString($id),
            displayName: $displayName,
            personnelNumber: null,
            areaId: $areaId,
            isMinor: $isMinor,
            weeklyWorkDays: 5,
            weeklyHours: $weeklyHours,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 0.0,
            overtimeCarryoverMinutes: 0,
            azvDays: 0.0,
            regenerationDays: 0.0,
            sortOrder: $sortOrder,
            isActive: true,
            qualification: $qualification,
            isKeyHolder: $isKeyHolder,
        );
    }
}
