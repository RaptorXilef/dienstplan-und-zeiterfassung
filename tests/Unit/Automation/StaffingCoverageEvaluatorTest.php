<?php

declare(strict_types=1);

namespace App\Tests\Unit\Automation;

use App\Automation\Domain\StaffingCoverageEvaluator;
use App\Contracts\Automation\CoverageStatus;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\DayEventRecord;
use App\Contracts\Workspace\EducationStatus;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\NonFacilityDayKind;
use App\Contracts\Workspace\NonFacilityDayMode;
use App\Contracts\Workspace\NonFacilityDayRuleRecord;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffingRuleRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\StaffQualification;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\Minutes;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\TimeOfDay;
use App\SharedKernel\Domain\TimeRange;
use App\ShiftPlanning\Domain\BreakCalculationMode;
use App\ShiftPlanning\Domain\DailyShiftEntry;
use App\ShiftPlanning\Domain\DailyWorkTimeCalculator;
use PHPUnit\Framework\TestCase;

final class StaffingCoverageEvaluatorTest extends TestCase
{
    private StaffingCoverageEvaluator $evaluator;

    protected function setUp(): void
    {
        $this->evaluator = new StaffingCoverageEvaluator();
    }

    public function testDetectsExactTimeSliceGapInsideRuleWindow(): void
    {
        $staffA = $this->makeStaff('0195b6a0-0000-7000-8000-000000000101', 'MA A', StaffQualification::Fachkraft, false, true);
        $staffB = $this->makeStaff('0195b6a0-0000-7000-8000-000000000102', 'MA B', StaffQualification::Fachkraft, false, true);

        $rule = new StaffingRuleRecord(
            id: '0195b6a0-0000-7000-8000-000000001001',
            name: 'Fruehdienst',
            areaId: null,
            weekdays: [1],
            shiftTypeId: null,
            startHour: 6,
            startMinute: 15,
            endHour: 7,
            endMinute: 30,
            minStaff: 1,
            minQualifiedAdults: 1,
        );

        $week = new WeekScheduleRecord(
            weekNumber: 10,
            employeeRows: [
                new EmployeeWeekRecord($staffA->id, [
                    1 => new DayEntryRecord(1, block1: new ShiftBlockRecord(6, 15, 7, 0)),
                ]),
                new EmployeeWeekRecord($staffB->id, [
                    1 => new DayEntryRecord(1, block1: new ShiftBlockRecord(7, 15, 8, 0)),
                ]),
            ],
        );

        $report = $this->evaluator->evaluate($week, [$staffA, $staffB], [$rule]);

        self::assertSame(1, $report->violationCount);
        self::assertSame(CoverageStatus::Violation, $report->overallStatus());
        self::assertCount(1, $report->findings);

        $finding = $report->findings[0];
        self::assertSame(0, $finding->minObservedStaff);
        self::assertSame(1, $finding->maxObservedStaff);
        self::assertCount(1, $finding->issues);
        self::assertSame('07:00', $finding->issues[0]->startFormatted);
        self::assertSame('07:15', $finding->issues[0]->endFormatted);
        self::assertStringContainsString('0 statt mind. 1', $finding->issues[0]->reason);
    }

    public function testDetectsExactMaxStaffViolation(): void
    {
        $staffA = $this->makeStaff('0195b6a0-0000-7000-8000-000000000101', 'MA A');
        $staffB = $this->makeStaff('0195b6a0-0000-7000-8000-000000000102', 'MA B');
        $staffC = $this->makeStaff('0195b6a0-0000-7000-8000-000000000103', 'MA C');

        $rule = new StaffingRuleRecord(
            id: '0195b6a0-0000-7000-8000-000000001002',
            name: 'Spaetdienst',
            areaId: null,
            weekdays: [2],
            shiftTypeId: null,
            startHour: 16,
            startMinute: 30,
            endHour: 17,
            endMinute: 30,
            minStaff: 2,
            idealStaff: null,
            maxStaff: 2,
            minQualifiedAdults: 1,
        );

        $week = new WeekScheduleRecord(
            weekNumber: 10,
            employeeRows: [
                new EmployeeWeekRecord($staffA->id, [2 => new DayEntryRecord(2, block1: new ShiftBlockRecord(10, 0, 17, 30))]),
                new EmployeeWeekRecord($staffB->id, [2 => new DayEntryRecord(2, block1: new ShiftBlockRecord(10, 0, 17, 30))]),
                new EmployeeWeekRecord($staffC->id, [2 => new DayEntryRecord(2, block1: new ShiftBlockRecord(16, 30, 17, 0))]),
            ],
        );

        $report = $this->evaluator->evaluate($week, [$staffA, $staffB, $staffC], [$rule]);

        self::assertSame(1, $report->violationCount);
        $finding = $report->findings[0];
        self::assertSame(CoverageStatus::Violation, $finding->status);
        self::assertSame(2, $finding->minObservedStaff);
        self::assertSame(3, $finding->maxObservedStaff);
        self::assertCount(1, $finding->issues);
        self::assertSame('16:30', $finding->issues[0]->startFormatted);
        self::assertSame('17:00', $finding->issues[0]->endFormatted);
        self::assertStringContainsString('3 statt max. 2', $finding->issues[0]->reason);
    }

    public function testMinQualifiedAdultsDistinguishesFachkraftFromTraineesAndMinors(): void
    {
        $fachkraft = $this->makeStaff('0195b6a0-0000-7000-8000-000000000101', 'Fachkraft', StaffQualification::Fachkraft, false);
        $azubi1 = $this->makeStaff('0195b6a0-0000-7000-8000-000000000102', 'Azubi 1', StaffQualification::Auszubildender, false);
        $azubi2 = $this->makeStaff('0195b6a0-0000-7000-8000-000000000103', 'Azubi 2', StaffQualification::Auszubildender, false);
        $minor = $this->makeStaff('0195b6a0-0000-7000-8000-000000000104', 'Minor', StaffQualification::Ergaenzungskraft, true);

        $rule = new StaffingRuleRecord(
            id: '0195b6a0-0000-7000-8000-000000001003',
            name: 'Kernzeit',
            areaId: null,
            weekdays: [1],
            shiftTypeId: null,
            startHour: 9,
            startMinute: 30,
            endHour: 14,
            endMinute: 30,
            minStaff: 2,
            minQualifiedAdults: 1,
        );

        // 1 Fachkraft + 1 Azubi -> Optimal
        $passingWeek = new WeekScheduleRecord(
            weekNumber: 11,
            employeeRows: [
                new EmployeeWeekRecord($fachkraft->id, [1 => new DayEntryRecord(1, block1: new ShiftBlockRecord(8, 0, 15, 0))]),
                new EmployeeWeekRecord($azubi1->id, [1 => new DayEntryRecord(1, block1: new ShiftBlockRecord(8, 0, 15, 0))]),
            ],
        );
        $passReport = $this->evaluator->evaluate($passingWeek, [$fachkraft, $azubi1], [$rule]);
        self::assertSame(CoverageStatus::Optimal, $passReport->overallStatus());
        self::assertSame(1, $passReport->findings[0]->minObservedQualifiedAdults);

        // 2 Azubis -> Violation on minQualifiedAdults
        $failingWeekAzubis = new WeekScheduleRecord(
            weekNumber: 11,
            employeeRows: [
                new EmployeeWeekRecord($azubi1->id, [1 => new DayEntryRecord(1, block1: new ShiftBlockRecord(8, 0, 15, 0))]),
                new EmployeeWeekRecord($azubi2->id, [1 => new DayEntryRecord(1, block1: new ShiftBlockRecord(8, 0, 15, 0))]),
            ],
        );
        $failReportAzubis = $this->evaluator->evaluate($failingWeekAzubis, [$azubi1, $azubi2], [$rule]);
        self::assertSame(CoverageStatus::Violation, $failReportAzubis->overallStatus());
        self::assertSame(2, $failReportAzubis->findings[0]->minObservedStaff);
        self::assertSame(0, $failReportAzubis->findings[0]->minObservedQualifiedAdults);

        // 1 Minor + 1 Azubi -> Violation (minor is never a qualified adult!)
        $failingWeekMinor = new WeekScheduleRecord(
            weekNumber: 11,
            employeeRows: [
                new EmployeeWeekRecord($minor->id, [1 => new DayEntryRecord(1, block1: new ShiftBlockRecord(8, 0, 15, 0))]),
                new EmployeeWeekRecord($azubi1->id, [1 => new DayEntryRecord(1, block1: new ShiftBlockRecord(8, 0, 15, 0))]),
            ],
        );
        $failReportMinor = $this->evaluator->evaluate($failingWeekMinor, [$minor, $azubi1], [$rule]);
        self::assertSame(CoverageStatus::Violation, $failReportMinor->overallStatus());
        self::assertSame(0, $failReportMinor->findings[0]->minObservedQualifiedAdults);
    }

    public function testIdealStaffSoftTargetProducesBelowIdealOrOptimal(): void
    {
        $staff = [
            $this->makeStaff('0195b6a0-0000-7000-8000-000000000101', 'MA 1'),
            $this->makeStaff('0195b6a0-0000-7000-8000-000000000102', 'MA 2'),
            $this->makeStaff('0195b6a0-0000-7000-8000-000000000103', 'MA 3'),
            $this->makeStaff('0195b6a0-0000-7000-8000-000000000104', 'MA 4'),
        ];

        $rule = new StaffingRuleRecord(
            id: '0195b6a0-0000-7000-8000-000000001004',
            name: 'Kernzeit Ideal 4',
            areaId: null,
            weekdays: [3],
            shiftTypeId: null,
            startHour: 9,
            startMinute: 30,
            endHour: 14,
            endMinute: 30,
            minStaff: 2,
            idealStaff: 4,
            maxStaff: null,
            minQualifiedAdults: 1,
        );

        // 3 staff -> BelowIdeal (amber)
        $threeWeek = new WeekScheduleRecord(
            weekNumber: 12,
            employeeRows: [
                new EmployeeWeekRecord($staff[0]->id, [3 => new DayEntryRecord(3, block1: new ShiftBlockRecord(8, 0, 15, 0))]),
                new EmployeeWeekRecord($staff[1]->id, [3 => new DayEntryRecord(3, block1: new ShiftBlockRecord(8, 0, 15, 0))]),
                new EmployeeWeekRecord($staff[2]->id, [3 => new DayEntryRecord(3, block1: new ShiftBlockRecord(8, 0, 15, 0))]),
            ],
        );
        $belowReport = $this->evaluator->evaluate($threeWeek, $staff, [$rule]);
        self::assertSame(0, $belowReport->violationCount);
        self::assertSame(1, $belowReport->belowIdealCount);
        self::assertSame(CoverageStatus::BelowIdeal, $belowReport->overallStatus());

        // 4 staff -> Optimal (green)
        $fourWeek = new WeekScheduleRecord(
            weekNumber: 12,
            employeeRows: [
                new EmployeeWeekRecord($staff[0]->id, [3 => new DayEntryRecord(3, block1: new ShiftBlockRecord(8, 0, 15, 0))]),
                new EmployeeWeekRecord($staff[1]->id, [3 => new DayEntryRecord(3, block1: new ShiftBlockRecord(8, 0, 15, 0))]),
                new EmployeeWeekRecord($staff[2]->id, [3 => new DayEntryRecord(3, block1: new ShiftBlockRecord(8, 0, 15, 0))]),
                new EmployeeWeekRecord($staff[3]->id, [3 => new DayEntryRecord(3, block1: new ShiftBlockRecord(8, 0, 15, 0))]),
            ],
        );
        $optimalReport = $this->evaluator->evaluate($fourWeek, $staff, [$rule]);
        self::assertSame(0, $optimalReport->violationCount);
        self::assertSame(0, $optimalReport->belowIdealCount);
        self::assertSame(1, $optimalReport->optimalCount);
        self::assertSame(CoverageStatus::Optimal, $optimalReport->overallStatus());
    }

    public function testKeyHolderSplitShiftAbsencesAndHolidaySkip(): void
    {
        $areaA = AreaId::fromString('0195b6a0-0000-7000-8000-000000000010');
        $areaB = AreaId::fromString('0195b6a0-0000-7000-8000-000000000020');

        $noKeyStaff = $this->makeStaff('0195b6a0-0000-7000-8000-000000000101', 'Ohne Schluessel', StaffQualification::Fachkraft, false, false, $areaA);
        $keyHolderSplit = $this->makeStaff('0195b6a0-0000-7000-8000-000000000102', 'Mit Schluessel', StaffQualification::Fachkraft, false, true, $areaA);
        $absentStaff = $this->makeStaff('0195b6a0-0000-7000-8000-000000000103', 'Im Urlaub', StaffQualification::Fachkraft, false, true, $areaA);
        $otherAreaStaff = $this->makeStaff('0195b6a0-0000-7000-8000-000000000104', 'Anderer Bereich', StaffQualification::Fachkraft, false, true, $areaB);

        $rule = new StaffingRuleRecord(
            id: '0195b6a0-0000-7000-8000-000000001005',
            name: 'Bereich A Schluessel',
            areaId: $areaA,
            weekdays: [1, 2, 3, 4],
            shiftTypeId: null,
            startHour: 6,
            startMinute: 15,
            endHour: 7,
            endMinute: 30,
            minStaff: 1,
            minQualifiedAdults: 1,
            requireKeyHolder: true,
        );

        $week = new WeekScheduleRecord(
            weekNumber: 15,
            facilityDayNotices: [4 => 'Feiertag'],
            employeeRows: [
                // Day 1: noKeyStaff only -> fails keyHolder! (otherAreaStaff is in areaB so excluded)
                new EmployeeWeekRecord($noKeyStaff->id, [
                    1 => new DayEntryRecord(1, block1: new ShiftBlockRecord(6, 15, 7, 30)),
                ]),
                new EmployeeWeekRecord($otherAreaStaff->id, [
                    1 => new DayEntryRecord(1, block1: new ShiftBlockRecord(6, 15, 7, 30)),
                ]),
                // Day 2: keyHolderSplit covers 06:15-06:45 (Block 1) and 06:45-07:30 (Block 2) -> Optimal!
                new EmployeeWeekRecord($keyHolderSplit->id, [
                    2 => new DayEntryRecord(
                        2,
                        block1: new ShiftBlockRecord(6, 15, 6, 45),
                        block2: new ShiftBlockRecord(6, 45, 7, 30),
                    ),
                ]),
                // Day 3: absentStaff has Urlaub even with shift times -> excluded -> Violation!
                new EmployeeWeekRecord($absentStaff->id, [
                    3 => new DayEntryRecord(3, block1: new ShiftBlockRecord(6, 15, 7, 30), dayNote: 'Urlaub'),
                ]),
            ],
        );

        $report = $this->evaluator->evaluate(
            $week,
            [$noKeyStaff, $keyHolderSplit, $absentStaff, $otherAreaStaff],
            [$rule],
            [$areaA->toString() => 'Krippe'],
        );

        self::assertSame(2, $report->violationCount);
        self::assertSame(1, $report->optimalCount);
        self::assertSame(1, $report->holidaySkippedCount);

        self::assertSame(CoverageStatus::Violation, $report->dayStatus(1));
        self::assertFalse($report->findingsByDay()[1][0]->keyHolderCovered);
        self::assertStringContainsString('kein Schluesseltraeger', $report->findingsByDay()[1][0]->issues[0]->reason);

        self::assertSame(CoverageStatus::Optimal, $report->dayStatus(2));
        self::assertTrue($report->findingsByDay()[2][0]->keyHolderCovered);

        self::assertSame(CoverageStatus::Violation, $report->dayStatus(3));
        self::assertSame(0, $report->findingsByDay()[3][0]->minObservedStaff);

        self::assertSame(CoverageStatus::HolidaySkipped, $report->dayStatus(4));
    }

    public function testCountsAsQualifiedSpecialistDayExactEighteenthBirthdayAndExternalItTagExclusion(): void
    {
        // KW 19 of 2027: Mon 2027-05-10, Tue 2027-05-11 (age 17), Wed 2027-05-12 (18th birthday!)
        $fsjStaff = new StaffMemberRecord(
            id: StaffId::fromString('0195b6a0-0000-7000-8000-000000000301'),
            displayName: 'FSJ Kraft',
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
            qualification: StaffQualification::SchuelerPraktikant,
            educationStatus: EducationStatus::FsjBfd,
            countsAsQualifiedSpecialist: false,
        );

        $birthdaySpecialist = new StaffMemberRecord(
            id: StaffId::fromString('0195b6a0-0000-7000-8000-000000000302'),
            displayName: 'Geburtstag Fachkraft',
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
            sortOrder: 1,
            isActive: true,
            qualification: StaffQualification::Fachkraft,
            birthDate: '2009-05-12',
            educationStatus: EducationStatus::StaatlichAnerkannterErzieher,
            countsAsQualifiedSpecialist: true,
        );

        $itStaff = new StaffMemberRecord(
            id: StaffId::fromString('0195b6a0-0000-7000-8000-000000000303'),
            displayName: 'IT Fachkraft',
            personnelNumber: null,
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
            nonFacilityDayRule: new NonFacilityDayRuleRecord(
                mode: NonFacilityDayMode::Fixed,
                kind: NonFacilityDayKind::ExternalWorkDay,
                label: 'IT-Tag',
                externalWorkHours: 8.0,
                fixedWeekdays: [4],
                daysPerWeek: 1,
            ),
        );

        $rule = new StaffingRuleRecord(
            id: '0195b6a0-0000-7000-8000-000000003001',
            name: 'Kernzeit',
            areaId: null,
            weekdays: [1, 2, 3, 4],
            shiftTypeId: null,
            startHour: 8,
            startMinute: 0,
            endHour: 12,
            endMinute: 0,
            minStaff: 1,
            minQualifiedAdults: 1,
        );

        $week = new WeekScheduleRecord(
            weekNumber: 19,
            employeeRows: [
                // Mon: only FSJ (countsAsQualifiedSpecialist = false) -> violation!
                new EmployeeWeekRecord($fsjStaff->id, [
                    1 => new DayEntryRecord(1, block1: new ShiftBlockRecord(8, 0, 12, 0)),
                ]),
                // Tue (age 17 -> violation!) & Wed (18th birthday -> optimal!)
                new EmployeeWeekRecord($birthdaySpecialist->id, [
                    2 => new DayEntryRecord(2, block1: new ShiftBlockRecord(8, 0, 12, 0)),
                    3 => new DayEntryRecord(3, block1: new ShiftBlockRecord(8, 0, 12, 0)),
                ]),
                // Thu: IT-Tag (even if someone typed a block, external workday MUST NOT count toward facility coverage!)
                new EmployeeWeekRecord($itStaff->id, [
                    4 => new DayEntryRecord(4, block1: new ShiftBlockRecord(8, 0, 12, 0), dayNote: 'IT-Tag'),
                ]),
            ],
        );

        $report = $this->evaluator->evaluate($week, [$fsjStaff, $birthdaySpecialist, $itStaff], [$rule], [], 2027);

        self::assertSame(CoverageStatus::Violation, $report->dayStatus(1), 'FSJ must fail minQualifiedAdults');
        self::assertSame(CoverageStatus::Violation, $report->dayStatus(2), 'Day before 18th birthday must fail minQualifiedAdults');
        self::assertSame(CoverageStatus::Optimal, $report->dayStatus(3), 'On 18th birthday specialist must pass minQualifiedAdults');
        self::assertSame(CoverageStatus::Violation, $report->dayStatus(4), 'External IT-Tag must be excluded from facility coverage');
        self::assertSame(0, $report->findingsByDay()[4][0]->minObservedStaff);
    }

    public function testMpaAndHomeofficeExcludedFromGroupCoverageWhilePreservingWorkingTime(): void
    {
        $group1 = AreaId::fromString('0195b6a0-0000-7000-8000-000000004001');
        $staffA = $this->makeStaff('0195b6a0-0000-7000-8000-000000004011', 'Fachkraft Eins', StaffQualification::Fachkraft, false, true, $group1);

        $group1Rule = new StaffingRuleRecord(
            id: 'rule-group1-core',
            name: 'Gruppe 1 Kernzeit',
            areaId: $group1,
            weekdays: [1, 2, 3],
            shiftTypeId: null,
            startHour: 8,
            startMinute: 0,
            endHour: 16,
            endMinute: 0,
            minStaff: 1,
            minQualifiedAdults: 1,
        );

        $week = new WeekScheduleRecord(
            weekNumber: 20,
            employeeRows: [
                new EmployeeWeekRecord($staffA->id, [
                    // Mon: 08:00-16:00 with MPA 10:00-12:00 -> gap ONLY during 10:00-12:00!
                    1 => new DayEntryRecord(
                        dayOfWeek: 1,
                        block1: new ShiftBlockRecord(8, 0, 16, 0),
                        dayEvents: [
                            new DayEventRecord(
                                id: 'evt-mpa',
                                templateId: null,
                                code: 'mpa',
                                title: 'MPA',
                                startHour: 10,
                                startMinute: 0,
                                endHour: 12,
                                endMinute: 0,
                                countsInGroupCoverage: false,
                            ),
                        ],
                    ),
                    // Tue: legacy dayNote "Homeoffice" -> 0 coverage all day
                    2 => new DayEntryRecord(2, block1: new ShiftBlockRecord(8, 0, 16, 0), dayNote: 'Homeoffice'),
                    // Wed: legacy dayNote "MPA" -> 0 coverage all day
                    3 => new DayEntryRecord(3, block1: new ShiftBlockRecord(8, 0, 16, 0), dayNote: 'MPA'),
                ]),
            ],
        );

        $report = $this->evaluator->evaluate($week, [$staffA], [$group1Rule], [$group1->toString() => 'Gruppe 1'], 2026);

        self::assertSame(CoverageStatus::Violation, $report->dayStatus(1));
        $monFinding = $report->findingsByDay()[1][0];
        self::assertCount(1, $monFinding->issues);
        self::assertSame('10:00', $monFinding->issues[0]->startFormatted);
        self::assertSame('12:00', $monFinding->issues[0]->endFormatted);
        self::assertSame(0, $monFinding->issues[0]->observedStaff);

        self::assertSame(CoverageStatus::Violation, $report->dayStatus(2));
        self::assertSame(0, $report->findingsByDay()[2][0]->maxObservedStaff);

        self::assertSame(CoverageStatus::Violation, $report->dayStatus(3));
        self::assertSame(0, $report->findingsByDay()[3][0]->maxObservedStaff);

        // Verify employee still earns full normal working time for MPA and Homeoffice
        $workCalc = new DailyWorkTimeCalculator();
        $mpaWorkResult = $workCalc->calculate(
            new DailyShiftEntry(
                firstBlock: new TimeRange(new TimeOfDay(8, 0), new TimeOfDay(16, 0)),
                note: 'MPA',
            ),
            Minutes::fromInt(480),
            false,
            BreakCalculationMode::MinuteExact,
        );
        self::assertSame(480, $mpaWorkResult->grossTime->toInt());
        self::assertSame(450, $mpaWorkResult->netTime->toInt());

        $hoWorkResult = $workCalc->calculate(
            new DailyShiftEntry(note: 'Homeoffice'),
            Minutes::fromInt(480),
            false,
            BreakCalculationMode::MinuteExact,
        );
        self::assertSame(480, $hoWorkResult->netTime->toInt());
    }

    public function testCrossGroupSpringenTransfersQualifiedKeyHolderWithoutFacilityDoubleCount(): void
    {
        $group1 = AreaId::fromString('0195b6a0-0000-7000-8000-000000005001');
        $group2 = AreaId::fromString('0195b6a0-0000-7000-8000-000000005002');
        $jumper = $this->makeStaff('0195b6a0-0000-7000-8000-000000005011', 'Springer Fachkraft', StaffQualification::Fachkraft, false, true, $group1);
        $peerG1 = $this->makeStaff('0195b6a0-0000-7000-8000-000000005012', 'Kollege G1', StaffQualification::Ergaenzungskraft, false, false, $group1);

        $rules = [
            new StaffingRuleRecord(
                id: 'rule-g1',
                name: 'Gruppe 1',
                areaId: $group1,
                weekdays: [1, 2],
                shiftTypeId: null,
                startHour: 10,
                startMinute: 0,
                endHour: 12,
                endMinute: 0,
                minStaff: 2,
            ),
            new StaffingRuleRecord(
                id: 'rule-g2',
                name: 'Gruppe 2',
                areaId: $group2,
                weekdays: [1, 2],
                shiftTypeId: null,
                startHour: 10,
                startMinute: 0,
                endHour: 12,
                endMinute: 0,
                minStaff: 1,
                minQualifiedAdults: 1,
                requireKeyHolder: true,
            ),
            new StaffingRuleRecord(
                id: 'rule-house',
                name: 'Gesamthaus',
                areaId: null,
                weekdays: [1, 2],
                shiftTypeId: null,
                startHour: 10,
                startMinute: 0,
                endHour: 12,
                endMinute: 0,
                minStaff: 2,
                maxStaff: 2,
            ),
        ];

        $week = new WeekScheduleRecord(
            weekNumber: 21,
            employeeRows: [
                new EmployeeWeekRecord($jumper->id, [
                    // Mon: planner-entered Springen 10:00-12:00 G1 -> G2
                    1 => new DayEntryRecord(
                        dayOfWeek: 1,
                        block1: new ShiftBlockRecord(8, 0, 16, 0),
                        dayEvents: [
                            new DayEventRecord(
                                id: 'evt-spring-planned',
                                templateId: null,
                                code: 'springen',
                                title: 'Aushelfen / Springen',
                                startHour: 10,
                                startMinute: 0,
                                endHour: 12,
                                endMinute: 0,
                                countsInGroupCoverage: true,
                                targetAreaId: $group2,
                                enteredByEmployee: false,
                            ),
                        ],
                    ),
                    // Tue: spontaneous employee-entered Springen 10:00-12:00 G1 -> G2
                    2 => new DayEntryRecord(
                        dayOfWeek: 2,
                        block1: new ShiftBlockRecord(8, 0, 16, 0),
                        dayEvents: [
                            new DayEventRecord(
                                id: 'evt-spring-spontaneous',
                                templateId: null,
                                code: 'springen',
                                title: 'Aushelfen / Springen',
                                startHour: 10,
                                startMinute: 0,
                                endHour: 12,
                                endMinute: 0,
                                countsInGroupCoverage: true,
                                targetAreaId: $group2,
                                enteredByEmployee: true,
                            ),
                        ],
                    ),
                ]),
                new EmployeeWeekRecord($peerG1->id, [
                    1 => new DayEntryRecord(1, block1: new ShiftBlockRecord(8, 0, 16, 0)),
                    2 => new DayEntryRecord(2, block1: new ShiftBlockRecord(8, 0, 16, 0)),
                ]),
            ],
        );

        $report = $this->evaluator->evaluate(
            $week,
            [$jumper, $peerG1],
            $rules,
            [$group1->toString() => 'Gruppe 1', $group2->toString() => 'Gruppe 2'],
            2026,
        );

        foreach ([1, 2] as $day) {
            $findingsByRule = [];
            foreach ($report->findingsByDay()[$day] as $finding) {
                $findingsByRule[$finding->ruleId] = $finding;
            }

            // Group 1 drops from 2 to 1 during 10:00-12:00 -> Violation
            self::assertSame(CoverageStatus::Violation, $findingsByRule['rule-g1']->status);
            self::assertSame(1, $findingsByRule['rule-g1']->minObservedStaff);

            // Group 2 receives jumper (qualified adult + key holder) -> Optimal
            self::assertSame(CoverageStatus::Optimal, $findingsByRule['rule-g2']->status);
            self::assertSame(1, $findingsByRule['rule-g2']->minObservedStaff);
            self::assertSame(1, $findingsByRule['rule-g2']->minObservedQualifiedAdults);
            self::assertTrue($findingsByRule['rule-g2']->keyHolderCovered);

            // Facility-wide sees EXACTLY 2 staff (maxStaff=2 NOT violated -> no double counting!)
            self::assertSame(CoverageStatus::Optimal, $findingsByRule['rule-house']->status);
            self::assertSame(2, $findingsByRule['rule-house']->maxObservedStaff);
        }
    }

    private function makeStaff(
        string $id,
        string $name,
        StaffQualification $qualification = StaffQualification::Fachkraft,
        bool $isMinor = false,
        bool $isKeyHolder = false,
        ?AreaId $areaId = null,
    ): StaffMemberRecord {
        return new StaffMemberRecord(
            id: StaffId::fromString($id),
            displayName: $name,
            personnelNumber: null,
            areaId: $areaId,
            isMinor: $isMinor,
            weeklyWorkDays: 5,
            weeklyHours: 39.0,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 0.0,
            overtimeCarryoverMinutes: 0,
            azvDays: 0.0,
            regenerationDays: 0.0,
            sortOrder: 0,
            isActive: true,
            qualification: $qualification,
            isKeyHolder: $isKeyHolder,
        );
    }
}
