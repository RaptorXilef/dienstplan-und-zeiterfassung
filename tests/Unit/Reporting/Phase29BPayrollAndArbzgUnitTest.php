<?php

declare(strict_types=1);

namespace App\Tests\Unit\Reporting;

use App\AbsenceRequests\Application\Port\AbsenceRequestRepositoryInterface;
use App\AbsenceRequests\Application\Support\WorkspaceAbsenceSupport;
use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilitySummary;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Facility\OvertimeCalculationSource;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\Permission;
use App\Contracts\Security\RoleDefaultPermissions;
use App\Contracts\Security\UserRole;
use App\Contracts\TimeTracking\TrackedDaySummary;
use App\Contracts\TimeTracking\TrackedWorkTimeProviderInterface;
use App\Contracts\Workspace\ContractPhaseRecord;
use App\Contracts\Workspace\DailyDistributionMode;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\OvertimeCreditRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\Reporting\Application\Projection\AnnualWorkspaceProjectionService;
use App\Reporting\Application\Projection\ReportingStaffBalanceProjectionAdapter;
use App\SharedKernel\Domain\AnnualCutoffDate;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\IsoWeek;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\StartPagePreference;
use App\SharedKernel\Domain\TimeOfDay;
use App\SharedKernel\Domain\TimeRange;
use App\SharedKernel\Domain\UserId;
use App\SharedKernel\Domain\WorkLocation;
use App\ShiftPlanning\Application\WeekScheduleCalculatorService;
use App\ShiftPlanning\Domain\BreakCalculationMode;
use App\ShiftPlanning\Domain\BreakCalculator;
use App\ShiftPlanning\Domain\CrossWeekRestPeriodChecker;
use App\ShiftPlanning\Domain\DailyShiftDraft;
use App\ShiftPlanning\Domain\DailyShiftEntry;
use App\ShiftPlanning\Domain\EmployeeWeekDraft;
use App\ShiftPlanning\Domain\RollingAccounts;
use App\ShiftPlanning\Domain\ShiftBlockInput;
use App\ShiftPlanning\Domain\ShiftValidationErrorCode;
use App\ShiftPlanning\Domain\ShiftValidator;
use App\ShiftPlanning\Domain\WeeklyBalanceCalculator;
use App\ShiftPlanning\Domain\WeeklyCalculationInput;
use App\TimeTracking\Domain\LiveDayWorkSummaryCalculator;
use App\TimeTracking\Domain\MidnightIntervalSplitter;
use App\TimeTracking\Domain\MidnightSplitDaySlice;
use App\TimeTracking\Domain\PunchSessionStatus;
use App\TimeTracking\Domain\PunchState;
use App\TimeTracking\Domain\TimeInterval;
use App\TimeTracking\Domain\TrackedWorkTimeCalculator;
use PHPUnit\Framework\TestCase;

final class Phase29BPayrollAndArbzgUnitTest extends TestCase
{
    public function testS201DstFallBackSpringForwardOverlapAndSecondBoundaryParity(): void
    {
        $berlin = new \DateTimeZone('Europe/Berlin');
        $facilityId = FacilityId::fromString('019529b0-0000-7000-8000-000000000001');
        $staffId = StaffId::fromString('019529b0-0000-7000-8000-000000000101');
        $splitter = new MidnightIntervalSplitter();
        $trackedCalculator = new TrackedWorkTimeCalculator();
        $liveCalculator = new LiveDayWorkSummaryCalculator($trackedCalculator);

        // 1) Fall-back 2026-10-25: 01:00 CEST (+02:00) -> 04:00 CET (+01:00) = 240m real (NOT 180m)
        $fallBackStart = new \DateTimeImmutable('2026-10-25T01:00:00+02:00');
        $fallBackEnd = new \DateTimeImmutable('2026-10-25T04:00:00+01:00');
        $fallBackCalc = $trackedCalculator->calculate([new TimeInterval($fallBackStart, $fallBackEnd)], [], false, BreakCalculationMode::MinuteExact);
        self::assertSame(240, $fallBackCalc->grossMinutes->toInt());
        self::assertSame(240, $fallBackCalc->netMinutes->toInt());
        $fallBackSlice = $splitter->split('2026-10-25', [new TimeInterval($fallBackStart->setTimezone($berlin), $fallBackEnd->setTimezone($berlin))], [], 0, 0, 0, 240)[0];
        self::assertSame(240, $fallBackSlice->grossMinutes);

        // 2) Fall-back overlapping hour 2026-10-25: 02:30 CEST (+02:00) -> 02:15 CET (+01:00) = 45m real (NOT 0m)
        $overlapStart = new \DateTimeImmutable('2026-10-25T02:30:00+02:00');
        $overlapEnd = new \DateTimeImmutable('2026-10-25T02:15:00+01:00');
        $overlapCalc = $trackedCalculator->calculate([new TimeInterval($overlapStart, $overlapEnd)], [], false, BreakCalculationMode::MinuteExact);
        self::assertSame(45, $overlapCalc->netMinutes->toInt());
        $overlapSlice = $splitter->split('2026-10-25', [new TimeInterval($overlapStart->setTimezone($berlin), $overlapEnd->setTimezone($berlin))], [], 0, 0, 0, 45)[0];
        self::assertSame(45, $overlapSlice->grossMinutes);

        // 3) Spring-forward 2026-03-29: 01:00 CET (+01:00) -> 04:00 CEST (+02:00) = 120m real (NOT 180m)
        $springStart = new \DateTimeImmutable('2026-03-29T01:00:00+01:00');
        $springEnd = new \DateTimeImmutable('2026-03-29T04:00:00+02:00');
        $springCalc = $trackedCalculator->calculate([new TimeInterval($springStart, $springEnd)], [], false, BreakCalculationMode::MinuteExact);
        self::assertSame(120, $springCalc->netMinutes->toInt());
        $springSlice = $splitter->split('2026-03-29', [new TimeInterval($springStart->setTimezone($berlin), $springEnd->setTimezone($berlin))], [], 0, 0, 0, 120)[0];
        self::assertSame(120, $springSlice->grossMinutes);

        // 4) Second-boundary drift: 08:00:50 -> 16:01:10 = 28820s = 480m gross, 30m break -> 450m net (NOT 481m-30m=451m)
        $secStart = new \DateTimeImmutable('2026-05-04 08:00:50', $berlin);
        $secEnd = new \DateTimeImmutable('2026-05-04 16:01:10', $berlin);
        $secBreak = new TimeInterval(new \DateTimeImmutable('2026-05-04 12:00:00', $berlin), new \DateTimeImmutable('2026-05-04 12:30:00', $berlin));
        $secCalc = $trackedCalculator->calculate([new TimeInterval($secStart, $secEnd)], [$secBreak], false, BreakCalculationMode::MinuteExact);
        self::assertSame(480, $secCalc->grossMinutes->toInt());
        self::assertSame(450, $secCalc->netMinutes->toInt());
        $secLive = $liveCalculator->calculate(
            state: new PunchState(PunchSessionStatus::CheckedOut, [new TimeInterval($secStart, $secEnd)], [$secBreak]),
            now: $secEnd,
            isMinor: false,
            breakMode: BreakCalculationMode::MinuteExact,
        );
        self::assertSame(450, $secLive->creditedNetMinutes);
        $secSlice = $splitter->split('2026-05-04', [new TimeInterval($secStart, $secEnd)], [$secBreak], 30, 30, 0, 450)[0];
        self::assertSame(480, $secSlice->grossMinutes);

        // 5) Two-block sub-minute sum: 08:00:00-12:00:40 (14440s) + 12:30:00-16:30:40 (14440s) = 28880s = 481m (NOT 480m)
        $twoBlockSegs = [
            new TimeInterval(new \DateTimeImmutable('2026-05-05 08:00:00', $berlin), new \DateTimeImmutable('2026-05-05 12:00:40', $berlin)),
            new TimeInterval(new \DateTimeImmutable('2026-05-05 12:30:00', $berlin), new \DateTimeImmutable('2026-05-05 16:30:40', $berlin)),
        ];
        $twoBlockCalc = $trackedCalculator->calculate($twoBlockSegs, [], false, BreakCalculationMode::MinuteExact);
        self::assertSame(481, $twoBlockCalc->grossMinutes->toInt());
        self::assertSame(481, $twoBlockCalc->netMinutes->toInt());
        $twoBlockSlice = $splitter->split('2026-05-05', $twoBlockSegs, [], 0, 0, 0, 481)[0];
        self::assertSame(481, $twoBlockSlice->grossMinutes);

        $trackedByDate = [
            '2026-03-29' => $this->sliceToSummary($staffId, $springSlice),
            '2026-05-04' => $this->sliceToSummary($staffId, $secSlice),
            '2026-05-05' => $this->sliceToSummary($staffId, $twoBlockSlice),
            '2026-10-25' => $this->sliceToSummary($staffId, $fallBackSlice),
            // Separate date for overlapping block check to verify invalid wall-clock TimeRange(02:30, 02:15) still credits 45m
            '2026-10-26' => new TrackedDaySummary(
                date: '2026-10-26',
                staffId: $staffId,
                checkInHour: 2,
                checkInMinute: 30,
                checkOutHour: 2,
                checkOutMinute: 15,
                recordedBreakMinutes: 0,
                effectiveBreakMinutes: 0,
                netMinutes: 45,
                wasRetroactivelyEdited: false,
                confirmationStatus: 'confirmed',
                allBlocks: $overlapSlice->workBlocks,
                grossMinutes: null, // Verify resolvedGrossMinutes() fallback too
            ),
        ];

        $snapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: 'Kita DST',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            staffMembers: [$this->createStaff($staffId, 'Dora DST')],
            weeks: [],
        );

        $projectionService = new AnnualWorkspaceProjectionService(
            trackedWorkTimeProvider: $this->createTrackedProvider([$staffId->toString() => $trackedByDate]),
        );
        $emp = $projectionService->project($snapshot, useTrackedTime: true, timeTrackingEnabled: true)->findEmployee($staffId);
        self::assertNotNull($emp);

        self::assertSame(120, $emp->daysByIsoDate['2026-03-29']->netTime->toInt());
        self::assertSame(450, $emp->daysByIsoDate['2026-05-04']->netTime->toInt());
        self::assertSame(481, $emp->daysByIsoDate['2026-05-05']->netTime->toInt());
        self::assertSame(240, $emp->daysByIsoDate['2026-10-25']->netTime->toInt());
        self::assertSame(45, $emp->daysByIsoDate['2026-10-26']->netTime->toInt());
    }

    public function testS203WeeklyScheduleMatrixMatchesAnnualProjectionInTrackedTimeModeWithSingleBatchQuery(): void
    {
        $facilityId = FacilityId::fromString('019529b0-0000-7000-8000-000000000003');
        $staffId = StaffId::fromString('019529b0-0000-7000-8000-000000000103');

        // KW 20 (2026-05-11..15) and KW 21 (2026-05-18..22): planned 08:00-16:30 (8h net each day)
        $w20Days = [];
        $w21Days = [];
        for ($d = 1; $d <= 5; ++$d) {
            $w20Days[$d] = new DayEntryRecord($d, new ShiftBlockRecord(8, 0, 16, 30));
            $w21Days[$d] = new DayEntryRecord($d, new ShiftBlockRecord(8, 0, 16, 30));
        }

        $snapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: 'Kita Parity',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            staffMembers: [$this->createStaff($staffId, 'Paula Parity')],
            weeks: [
                new WeekScheduleRecord(20, [], [new EmployeeWeekRecord($staffId, $w20Days)]),
                new WeekScheduleRecord(21, [], [new EmployeeWeekRecord($staffId, $w21Days)]),
            ],
        );

        // Actual punches:
        // KW 20 Mon 2026-05-11: 9h net (+60m); Tue 2026-05-12: UNSTAMPED past shift (0m, -480m); Wed-Fri: 8h net each -> W20 Ist = 33h, Delta = -7h (-420m)
        // KW 21 Mon 2026-05-18: 6h30m net (-90m); Tue-Fri 2026-05-19..22: future/today not yet past -> planned 8h each -> W21 Ist = 38h30m, Delta = -1h30m (-90m)
        $trackedByDate = [
            '2026-05-11' => $this->makeTrackedDay('2026-05-11', $staffId, 8, 0, 17, 30, 30, 540),
            '2026-05-13' => $this->makeTrackedDay('2026-05-13', $staffId, 8, 0, 16, 30, 30, 480),
            '2026-05-14' => $this->makeTrackedDay('2026-05-14', $staffId, 8, 0, 16, 30, 30, 480),
            '2026-05-15' => $this->makeTrackedDay('2026-05-15', $staffId, 8, 0, 16, 30, 30, 480),
            '2026-05-18' => $this->makeTrackedDay('2026-05-18', $staffId, 8, 0, 15, 0, 30, 390),
        ];

        $batchQueryCount = 0;
        $trackedProvider = $this->createTrackedProvider([$staffId->toString() => $trackedByDate], $batchQueryCount);
        $today = new \DateTimeImmutable('2026-05-19', new \DateTimeZone('UTC'));

        $facility = new FacilitySummary(
            id: $facilityId,
            name: 'Kita Parity',
            type: FacilityType::Kita,
            planningYear: 2026,
            timeTrackingEnabled: true,
            overtimeCalculationSource: OvertimeCalculationSource::TrackedTime,
        );

        $scheduleService = new WeekScheduleCalculatorService(trackedWorkTimeProvider: $trackedProvider);
        $weekView = $scheduleService->calculateWeekView(
            facility: $facility,
            areas: [],
            snapshot: $snapshot,
            isoWeek: new IsoWeek(2026, 21),
            actor: $this->createActor($facilityId),
            selectedAreaId: null,
            requestedDetailLevel: 3,
            isDirty: false,
            today: $today,
        );

        self::assertSame(1, $batchQueryCount, 'Tracked time must be loaded in a single O(1) batch query.');
        self::assertCount(1, $weekView->rows);
        $row = $weekView->rows[0];

        $annualService = new AnnualWorkspaceProjectionService(trackedWorkTimeProvider: $trackedProvider);
        $empProjection = $annualService->project(
            $snapshot,
            useTrackedTime: true,
            timeTrackingEnabled: true,
            today: $today,
        )->findEmployee($staffId);
        self::assertNotNull($empProjection);
        $annualW21 = $empProjection->weeklyResults['2026-21'];

        self::assertSame(2310, $row->weeklyActualMinutes);
        self::assertSame($annualW21->weeklyActual->toInt(), $row->weeklyActualMinutes);
        self::assertSame(-90, $row->weeklyDeltaMinutes);
        self::assertSame($annualW21->weeklyDelta->toInt(), $row->weeklyDeltaMinutes);
        self::assertSame(-510, $row->overtimeBalanceMinutes);
        self::assertSame($annualW21->newOvertimeBalance->toInt(), $row->overtimeBalanceMinutes);
    }

    public function testS204MidWeekCustomFixedEntryPhaseChangeWeekendVacationAndPartTimeExit(): void
    {
        $facilityId = FacilityId::fromString('019529b0-0000-7000-8000-000000000004');
        $projectionService = new AnnualWorkspaceProjectionService();

        // 1) Mid-week CustomFixed entry Wed 2026-05-06 (Mon-Thu 8h, Fri 0h) -> Soll = 16:00 (960m), zero phantom deficit
        $s1 = StaffId::fromString('019529b0-0000-7000-8000-000000000141');
        $staff1 = new StaffMemberRecord(
            id: $s1,
            displayName: 'Clara CustomEntry',
            personnelNumber: null,
            areaId: null,
            isMinor: false,
            weeklyWorkDays: 4,
            weeklyHours: 32.0,
            annualLeaveDays: 24.0,
            carryoverLeaveDays: 0.0,
            overtimeCarryoverMinutes: 0,
            azvDays: 0.0,
            regenerationDays: 0.0,
            sortOrder: 1,
            isActive: true,
            entryDate: '2026-05-06',
            defaultDistributionMode: DailyDistributionMode::CustomFixed,
            defaultFixedWeekdayHours: [1 => 8.0, 2 => 8.0, 3 => 8.0, 4 => 8.0, 5 => 0.0],
        );
        $snap1 = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: 'Kita S204',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            staffMembers: [$staff1],
            weeks: [
                new WeekScheduleRecord(19, [], [
                    new EmployeeWeekRecord($s1, [
                        3 => new DayEntryRecord(3, new ShiftBlockRecord(8, 0, 16, 30)),
                        4 => new DayEntryRecord(4, new ShiftBlockRecord(8, 0, 16, 30)),
                    ]),
                ]),
            ],
        );
        $proj1 = $projectionService->project($snap1)->findEmployee($s1);
        self::assertNotNull($proj1);
        self::assertSame(960, $proj1->weeklyResults['2026-19']->weeklyTarget->toInt());
        self::assertSame(960, $proj1->weeklyResults['2026-19']->weeklyActual->toInt());
        self::assertSame(0, $proj1->weeklyResults['2026-19']->weeklyDelta->toInt());

        // 2) Mid-week phase change: Mon-Tue (2026-05-04..05) CustomFixed 40h/4d (Mon-Thu 10h, Fri 0h) + Wed-Fri (2026-05-06..08) Even 39h/5d
        $s2 = StaffId::fromString('019529b0-0000-7000-8000-000000000142');
        $staff2 = new StaffMemberRecord(
            id: $s2,
            displayName: 'Peter PhaseChange',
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
            sortOrder: 2,
            isActive: true,
            contractPhases: [
                new ContractPhaseRecord(
                    validFrom: '2026-01-01',
                    validTo: '2026-05-05',
                    weeklyHours: 40.0,
                    weeklyWorkDays: 4,
                    distributionMode: DailyDistributionMode::CustomFixed,
                    fixedWeekdayHours: [1 => 10.0, 2 => 10.0, 3 => 10.0, 4 => 10.0, 5 => 0.0],
                ),
                new ContractPhaseRecord(
                    validFrom: '2026-05-06',
                    validTo: '2026-12-31',
                    weeklyHours: 39.0,
                    weeklyWorkDays: 5,
                    distributionMode: DailyDistributionMode::Even,
                ),
            ],
        );
        $snap2 = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: 'Kita S204',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            staffMembers: [$staff2],
            weeks: [
                new WeekScheduleRecord(19, [], [
                    new EmployeeWeekRecord($s2, [
                        1 => new DayEntryRecord(1, new ShiftBlockRecord(7, 0, 17, 45)),
                        2 => new DayEntryRecord(2, new ShiftBlockRecord(7, 0, 17, 45)),
                        3 => new DayEntryRecord(3, dayNote: 'Urlaub'),
                        4 => new DayEntryRecord(4, dayNote: 'Urlaub'),
                        5 => new DayEntryRecord(5, dayNote: 'Urlaub'),
                    ]),
                ]),
            ],
        );
        $proj2 = $projectionService->project($snap2)->findEmployee($s2);
        self::assertNotNull($proj2);
        // 10h + 10h + 3 * 7h48m (468m) = 1200 + 1404 = 2604m (43:24)
        self::assertSame(2604, $proj2->weeklyResults['2026-19']->weeklyTarget->toInt());
        self::assertSame(2604, $proj2->weeklyResults['2026-19']->weeklyActual->toInt());
        self::assertSame(0, $proj2->weeklyResults['2026-19']->weeklyDelta->toInt());

        // 3) Saturday CustomFixed shift (Mon 0h, Tue-Sat 8h = 40h) + Saturday "Urlaub" deducts 1.0 leave day & pays 08:00
        $s3 = StaffId::fromString('019529b0-0000-7000-8000-000000000143');
        $staff3 = new StaffMemberRecord(
            id: $s3,
            displayName: 'Samira Samstag',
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
            sortOrder: 3,
            isActive: true,
            defaultDistributionMode: DailyDistributionMode::CustomFixed,
            defaultFixedWeekdayHours: [1 => 0.0, 2 => 8.0, 3 => 8.0, 4 => 8.0, 5 => 8.0, 6 => 8.0],
        );
        $snap3 = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: 'Kita S204',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            staffMembers: [$staff3],
            weeks: [
                new WeekScheduleRecord(19, [], [
                    new EmployeeWeekRecord($s3, [
                        2 => new DayEntryRecord(2, new ShiftBlockRecord(8, 0, 16, 30)),
                        3 => new DayEntryRecord(3, new ShiftBlockRecord(8, 0, 16, 30)),
                        4 => new DayEntryRecord(4, new ShiftBlockRecord(8, 0, 16, 30)),
                        5 => new DayEntryRecord(5, new ShiftBlockRecord(8, 0, 16, 30)),
                        6 => new DayEntryRecord(6, dayNote: 'Urlaub'),
                    ]),
                ]),
            ],
        );
        $proj3 = $projectionService->project($snap3)->findEmployee($s3);
        self::assertNotNull($proj3);
        self::assertSame(2400, $proj3->weeklyResults['2026-19']->weeklyTarget->toInt());
        self::assertSame(2400, $proj3->weeklyResults['2026-19']->weeklyActual->toInt());
        self::assertSame(0, $proj3->weeklyResults['2026-19']->weeklyDelta->toInt());
        self::assertSame(29.0, $proj3->endAccounts->vacationDays);
        self::assertSame(480, $proj3->daysByIsoDate['2026-05-09']->effectiveDailyTarget->toInt());

        // 4) 32h/4d Even exit Tue 2026-06-30 (KW 27 Mon 2026-06-29 + Tue 2026-06-30 active -> Soll = 16:00, Delta = 00:00)
        $s4 = StaffId::fromString('019529b0-0000-7000-8000-000000000144');
        $staff4 = new StaffMemberRecord(
            id: $s4,
            displayName: 'Eva ExitJuni',
            personnelNumber: null,
            areaId: null,
            isMinor: false,
            weeklyWorkDays: 4,
            weeklyHours: 32.0,
            annualLeaveDays: 24.0,
            carryoverLeaveDays: 0.0,
            overtimeCarryoverMinutes: 0,
            azvDays: 0.0,
            regenerationDays: 0.0,
            sortOrder: 4,
            isActive: true,
            exitDate: '2026-06-30',
        );
        $snap4 = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: 'Kita S204',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            staffMembers: [$staff4],
            weeks: [
                new WeekScheduleRecord(27, [], [
                    new EmployeeWeekRecord($s4, [
                        1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 16, 30)),
                        2 => new DayEntryRecord(2, new ShiftBlockRecord(8, 0, 16, 30)),
                    ]),
                ]),
            ],
        );
        $proj4 = $projectionService->project($snap4)->findEmployee($s4);
        self::assertNotNull($proj4);
        self::assertSame(960, $proj4->weeklyResults['2026-27']->weeklyTarget->toInt());
        self::assertSame(960, $proj4->weeklyResults['2026-27']->weeklyActual->toInt());
        self::assertSame(0, $proj4->weeklyResults['2026-27']->weeklyDelta->toInt());
    }

    public function testS209PublicHolidayNeverDeductsLeaveAzvRtOrIncrementsSickCounters(): void
    {
        $calculator = new WeeklyBalanceCalculator();
        $result = $calculator->calculate(new WeeklyCalculationInput(
            baseWorkdays: 5,
            contractWeeklyHours: 40.0,
            days: [
                new DailyShiftEntry(note: 'Urlaub', facilityDayInfo: 'Feiertag'),
                new DailyShiftEntry(note: 'AZV', facilityDayInfo: 'Feiertag'),
                new DailyShiftEntry(note: 'RT', facilityDayInfo: 'Feiertag'),
                new DailyShiftEntry(note: 'Krank', facilityDayInfo: 'Feiertag'),
                new DailyShiftEntry(note: 'KA', facilityDayInfo: 'Feiertag'),
            ],
            isYouth: false,
            breakMode: BreakCalculationMode::MinuteExact,
            previousAccounts: new RollingAccounts(vacationDays: 30.0, azvDays: 2.0, regenerationDays: 2.0),
        ));

        self::assertSame(30.0, $result->accounts->vacationDays);
        self::assertSame(2.0, $result->accounts->azvDays);
        self::assertSame(2.0, $result->accounts->regenerationDays);
        self::assertSame(0, $result->annualCounters->krank);
        self::assertSame(0, $result->annualCounters->krankMitAttest);
        self::assertSame(2400, $result->weeklyActual->toInt());
        self::assertSame(0, $result->weeklyDelta->toInt());
    }

    public function testS210NetWorkBreakThresholdsAndGracePeriodForAdultAndYouth(): void
    {
        $calculator = new TrackedWorkTimeCalculator();
        $utc = new \DateTimeZone('UTC');

        // Adult 08:00-17:30 (570m gross) with 30m break = 540m (9h00m exact net) -> 30m required, 0 warnings!
        $adult9h = $calculator->calculate(
            segments: [new TimeInterval(new \DateTimeImmutable('2026-06-15 08:00:00', $utc), new \DateTimeImmutable('2026-06-15 17:30:00', $utc))],
            breaks: [new TimeInterval(new \DateTimeImmutable('2026-06-15 12:00:00', $utc), new \DateTimeImmutable('2026-06-15 12:30:00', $utc))],
            isMinor: false,
            breakMode: BreakCalculationMode::MinuteExact,
        );
        self::assertSame(540, $adult9h->netMinutes->toInt());
        self::assertSame(30, $adult9h->statutoryBreakMinutes->toInt());
        self::assertFalse($adult9h->statutoryBreakWarningTriggered);

        // Adult 08:00-17:30 (570m gross) with 35m break (535m net) + 10m grace -> 5m grace applied, 30m billed, 540m net, 0 warnings!
        $adultGrace = $calculator->calculate(
            segments: [new TimeInterval(new \DateTimeImmutable('2026-06-15 08:00:00', $utc), new \DateTimeImmutable('2026-06-15 17:30:00', $utc))],
            breaks: [new TimeInterval(new \DateTimeImmutable('2026-06-15 12:00:00', $utc), new \DateTimeImmutable('2026-06-15 12:35:00', $utc))],
            isMinor: false,
            breakMode: BreakCalculationMode::MinuteExact,
            breakGracePeriodMinutes: 10,
        );
        self::assertSame(5, $adultGrace->appliedBreakGraceMinutes->toInt());
        self::assertSame(30, $adultGrace->effectiveBreakMinutes->toInt());
        self::assertSame(540, $adultGrace->netMinutes->toInt());
        self::assertFalse($adultGrace->statutoryBreakWarningTriggered);

        // Adult 08:00-17:31 (571m gross) with 30m break = 541m (> 9h net) -> 45m required, warning triggered!
        $adultOver9h = $calculator->calculate(
            segments: [new TimeInterval(new \DateTimeImmutable('2026-06-15 08:00:00', $utc), new \DateTimeImmutable('2026-06-15 17:31:00', $utc))],
            breaks: [new TimeInterval(new \DateTimeImmutable('2026-06-15 12:00:00', $utc), new \DateTimeImmutable('2026-06-15 12:30:00', $utc))],
            isMinor: false,
            breakMode: BreakCalculationMode::FullDeduction,
        );
        self::assertSame(45, $adultOver9h->statutoryBreakMinutes->toInt());
        self::assertTrue($adultOver9h->statutoryBreakWarningTriggered);

        // Youth 08:00-14:30 (390m gross) with 30m break = 360m (6h00m exact net) -> 30m required, 0 warnings!
        $youth6h = $calculator->calculate(
            segments: [new TimeInterval(new \DateTimeImmutable('2026-06-15 08:00:00', $utc), new \DateTimeImmutable('2026-06-15 14:30:00', $utc))],
            breaks: [new TimeInterval(new \DateTimeImmutable('2026-06-15 11:00:00', $utc), new \DateTimeImmutable('2026-06-15 11:30:00', $utc))],
            isMinor: true,
            breakMode: BreakCalculationMode::FullDeduction,
        );
        self::assertSame(360, $youth6h->netMinutes->toInt());
        self::assertSame(30, $youth6h->statutoryBreakMinutes->toInt());
        self::assertFalse($youth6h->statutoryBreakWarningTriggered);

        // Youth 08:00-14:31 (391m gross) with 30m break = 361m (> 6h net) -> 60m required, warning triggered!
        $youthOver6h = $calculator->calculate(
            segments: [new TimeInterval(new \DateTimeImmutable('2026-06-15 08:00:00', $utc), new \DateTimeImmutable('2026-06-15 14:31:00', $utc))],
            breaks: [new TimeInterval(new \DateTimeImmutable('2026-06-15 11:00:00', $utc), new \DateTimeImmutable('2026-06-15 11:30:00', $utc))],
            isMinor: true,
            breakMode: BreakCalculationMode::FullDeduction,
        );
        self::assertSame(60, $youthOver6h->statutoryBreakMinutes->toInt());
        self::assertTrue($youthOver6h->statutoryBreakWarningTriggered);

        // Multi-segment with overrideStampedBreakMinutes (no explicit break intervals): 200m + 200m = 400m gross, 45m override -> 355m net (<= 360m) -> 0m statutory
        $multiOverride = $calculator->calculate(
            segments: [
                new TimeInterval(new \DateTimeImmutable('2026-06-15 08:00:00', $utc), new \DateTimeImmutable('2026-06-15 11:20:00', $utc)),
                new TimeInterval(new \DateTimeImmutable('2026-06-15 11:30:00', $utc), new \DateTimeImmutable('2026-06-15 14:50:00', $utc)),
            ],
            breaks: [],
            isMinor: false,
            breakMode: BreakCalculationMode::FullDeduction,
            overrideStampedBreakMinutes: 45,
        );
        self::assertSame(0, $multiOverride->statutoryBreakMinutes->toInt());
        self::assertFalse($multiOverride->statutoryBreakWarningTriggered);

        // Multi-segment with open break ignored and break partially overlapping segment bounds
        $multiOpenBreak = $calculator->calculate(
            segments: [
                new TimeInterval(new \DateTimeImmutable('2026-06-15 08:00:00', $utc), new \DateTimeImmutable('2026-06-15 12:00:00', $utc)),
                new TimeInterval(new \DateTimeImmutable('2026-06-15 12:10:00', $utc), new \DateTimeImmutable('2026-06-15 15:00:00', $utc)),
            ],
            breaks: [
                new TimeInterval(new \DateTimeImmutable('2026-06-15 10:00:00', $utc), new \DateTimeImmutable('2026-06-15 10:30:00', $utc)),
                new TimeInterval(new \DateTimeImmutable('2026-06-15 13:00:00', $utc), null),
            ],
            isMinor: false,
            breakMode: BreakCalculationMode::FullDeduction,
        );
        // 240-30=210m + 170m = 380m (> 360m) -> 30m statutory break; stamped 30m >= 30m -> compliant
        self::assertSame(30, $multiOpenBreak->statutoryBreakMinutes->toInt());
        self::assertFalse($multiOpenBreak->statutoryBreakWarningTriggered);
    }

    public function testS211ThreeBlockContinuousStretchAcrossUncreditedGapsInBreakAndTrackedCalculators(): void
    {
        $breakCalc = new BreakCalculator();
        $trackedCalc = new TrackedWorkTimeCalculator($breakCalc);
        $utc = new \DateTimeZone('UTC');

        // Adult BreakCalculator: 08:00-11:30 (210m) + 10m gap + 11:40-15:10 (210m) + 30m gap + 15:40-16:40 (60m)
        // First two blocks form a 420m (7h > 6h) continuous stretch -> MUST require 30m intrinsic break (NEVER 0m!)
        $adultSplit = $breakCalc->calculate(
            firstBlock: TimeRange::fromStrings('08:00', '11:30'),
            secondBlock: TimeRange::fromStrings('11:40', '15:10'),
            isYouth: false,
            mode: BreakCalculationMode::MinuteExact,
            additionalBlocks: [TimeRange::fromStrings('15:40', '16:40')],
        );
        self::assertSame(30, $adultSplit->automaticBreak->toInt());

        // Adult 3-block 3h + 10m + 3h + 10m + 1h (420m continuous) in BreakCalculator & TrackedWorkTimeCalculator
        $adult3BlockBreak = $breakCalc->calculate(
            firstBlock: TimeRange::fromStrings('08:00', '11:00'),
            secondBlock: TimeRange::fromStrings('11:10', '14:10'),
            isYouth: false,
            mode: BreakCalculationMode::MinuteExact,
            additionalBlocks: [TimeRange::fromStrings('14:20', '15:20')],
        );
        self::assertSame(30, $adult3BlockBreak->automaticBreak->toInt());

        $adult3BlockTracked = $trackedCalc->calculate(
            segments: [
                new TimeInterval(new \DateTimeImmutable('2026-06-15 08:00:00', $utc), new \DateTimeImmutable('2026-06-15 11:30:00', $utc)),
                new TimeInterval(new \DateTimeImmutable('2026-06-15 11:40:00', $utc), new \DateTimeImmutable('2026-06-15 15:10:00', $utc)),
                new TimeInterval(new \DateTimeImmutable('2026-06-15 15:40:00', $utc), new \DateTimeImmutable('2026-06-15 16:40:00', $utc)),
            ],
            breaks: [],
            isMinor: false,
            breakMode: BreakCalculationMode::MinuteExact,
        );
        self::assertSame(30, $adult3BlockTracked->statutoryBreakMinutes->toInt());
        self::assertTrue($adult3BlockTracked->statutoryBreakWarningTriggered);

        // Youth BreakCalculator & TrackedWorkTimeCalculator: 08:00-10:30 (150m) + 10m + 10:40-13:10 (150m) + 30m + 13:40-14:40 (60m)
        // Continuous stretch = 300m (5h > 4.5h JArbSchG) -> MUST require 30m intrinsic break (NEVER 0m!)
        $youthBreak = $breakCalc->calculate(
            firstBlock: TimeRange::fromStrings('08:00', '10:30'),
            secondBlock: TimeRange::fromStrings('10:40', '13:10'),
            isYouth: true,
            mode: BreakCalculationMode::MinuteExact,
            additionalBlocks: [TimeRange::fromStrings('13:40', '14:40')],
        );
        self::assertSame(30, $youthBreak->automaticBreak->toInt());

        $youthTracked = $trackedCalc->calculate(
            segments: [
                new TimeInterval(new \DateTimeImmutable('2026-06-15 08:00:00', $utc), new \DateTimeImmutable('2026-06-15 10:30:00', $utc)),
                new TimeInterval(new \DateTimeImmutable('2026-06-15 10:40:00', $utc), new \DateTimeImmutable('2026-06-15 13:10:00', $utc)),
                new TimeInterval(new \DateTimeImmutable('2026-06-15 13:40:00', $utc), new \DateTimeImmutable('2026-06-15 14:40:00', $utc)),
            ],
            breaks: [],
            isMinor: true,
            breakMode: BreakCalculationMode::MinuteExact,
        );
        self::assertSame(30, $youthTracked->statutoryBreakMinutes->toInt());
        self::assertTrue($youthTracked->statutoryBreakWarningTriggered);

        // Youth 2h + 10m + 2h + 10m + 1h = 300m continuous -> 30m statutory break & warning
        $youthAllShortGaps = $trackedCalc->calculate(
            segments: [
                new TimeInterval(new \DateTimeImmutable('2026-06-15 08:00:00', $utc), new \DateTimeImmutable('2026-06-15 10:00:00', $utc)),
                new TimeInterval(new \DateTimeImmutable('2026-06-15 10:10:00', $utc), new \DateTimeImmutable('2026-06-15 12:10:00', $utc)),
                new TimeInterval(new \DateTimeImmutable('2026-06-15 12:20:00', $utc), new \DateTimeImmutable('2026-06-15 13:20:00', $utc)),
            ],
            breaks: [],
            isMinor: true,
            breakMode: BreakCalculationMode::MinuteExact,
        );
        self::assertSame(30, $youthAllShortGaps->statutoryBreakMinutes->toInt());
        self::assertTrue($youthAllShortGaps->statutoryBreakWarningTriggered);

        // Exact 870s boundary inside 3-block split: 210m + 14m30s (870s credited!) + 210m + 30m + 60m -> 0m intrinsic (neither stretch > 360m), 45-44=0 or 30-44=0
        $boundaryCredited = $trackedCalc->calculate(
            segments: [
                new TimeInterval(new \DateTimeImmutable('2026-06-15 08:00:00', $utc), new \DateTimeImmutable('2026-06-15 11:30:00', $utc)),
                new TimeInterval(new \DateTimeImmutable('2026-06-15 11:44:30', $utc), new \DateTimeImmutable('2026-06-15 15:14:30', $utc)),
                new TimeInterval(new \DateTimeImmutable('2026-06-15 15:44:30', $utc), new \DateTimeImmutable('2026-06-15 16:44:30', $utc)),
            ],
            breaks: [],
            isMinor: false,
            breakMode: BreakCalculationMode::MinuteExact,
        );
        self::assertSame(0, $boundaryCredited->statutoryBreakMinutes->toInt());
        self::assertFalse($boundaryCredited->statutoryBreakWarningTriggered);
    }

    public function testS212AbsenceHubBalanceParityIncludesAdditionalLeaveCreditsTrackedTimePhasesCutoffAndBirthday(): void
    {
        $facilityId = FacilityId::fromString('019529b0-0000-7000-8000-000000000012');
        $staffId = StaffId::fromString('019529b0-0000-7000-8000-000000000112');

        // Kita-Jahr cutoff 31.07. -> period 2025-08-01 .. 2026-07-31 for referenceDate 2026-05-15
        $facility = new FacilitySummary(
            id: $facilityId,
            name: 'Kita HubParity',
            type: FacilityType::Kita,
            planningYear: 2026,
            timeTrackingEnabled: true,
            overtimeCalculationSource: OvertimeCalculationSource::TrackedTime,
            annualSummaryCutoffDate: new AnnualCutoffDate(7, 31),
        );

        // Staff turns 18 on 2026-05-05, has +2 additionalLeaveDays, contract phase change (30h -> 40h), overtime credit (+120m)
        $staff = new StaffMemberRecord(
            id: $staffId,
            displayName: 'Hanna HubParity',
            personnelNumber: null,
            areaId: null,
            isMinor: true,
            weeklyWorkDays: 5,
            weeklyHours: 40.0,
            annualLeaveDays: 28.0,
            carryoverLeaveDays: 3.0,
            overtimeCarryoverMinutes: 60,
            azvDays: 2.0,
            regenerationDays: 1.0,
            sortOrder: 1,
            isActive: true,
            birthDate: '2008-05-05',
            additionalLeaveDays: 2.0,
            contractPhases: [
                new ContractPhaseRecord('2025-08-01', '2025-12-31', 30.0, 5),
                new ContractPhaseRecord('2026-01-01', '2026-07-31', 40.0, 5),
            ],
        );

        $credit = new OvertimeCreditRecord(
            id: '019529b0-0000-7000-8000-00000000c001',
            facilityId: $facilityId->toString(),
            staffId: $staffId->toString(),
            creditDate: '2026-05-06',
            minutes: 120,
            reasonPreset: 'Sonderarbeit',
            reason: 'Elternabend Vorbereitung',
            grantedByUserId: 'user-1',
            grantedByName: 'Leitung Test',
            grantedAt: new \DateTimeImmutable('2026-05-06 18:00:00', new \DateTimeZone('UTC')),
        );

        // KW 19 (2026-05-04..08): Mon Urlaub, Tue-Fri scheduled 8h; tracked Tue = 9h (+60m), Wed-Fri = 8h
        $week19 = new WeekScheduleRecord(19, [], [
            new EmployeeWeekRecord($staffId, [
                1 => new DayEntryRecord(1, dayNote: 'Urlaub'),
                2 => new DayEntryRecord(2, new ShiftBlockRecord(8, 0, 16, 30)),
                3 => new DayEntryRecord(3, new ShiftBlockRecord(8, 0, 16, 30)),
                4 => new DayEntryRecord(4, new ShiftBlockRecord(8, 0, 16, 30)),
                5 => new DayEntryRecord(5, new ShiftBlockRecord(8, 0, 16, 30)),
            ]),
        ]);

        $snap2025 = new WorkspaceSnapshot($facilityId, 2025, 'Kita HubParity', FacilityType::Kita, BreakCalculationSetting::MinuteExact, staffMembers: [$staff], weeks: []);
        $snap2026 = new WorkspaceSnapshot($facilityId, 2026, 'Kita HubParity', FacilityType::Kita, BreakCalculationSetting::MinuteExact, staffMembers: [$staff], weeks: [$week19], overtimeCredits: [$credit]);

        $trackedByDate = [
            '2026-05-05' => $this->makeTrackedDay('2026-05-05', $staffId, 8, 0, 17, 30, 30, 540),
            '2026-05-06' => $this->makeTrackedDay('2026-05-06', $staffId, 8, 0, 16, 30, 30, 480),
            '2026-05-07' => $this->makeTrackedDay('2026-05-07', $staffId, 8, 0, 16, 30, 30, 480),
            '2026-05-08' => $this->makeTrackedDay('2026-05-08', $staffId, 8, 0, 16, 30, 30, 480),
        ];

        $trackedProvider = $this->createTrackedProvider([$staffId->toString() => $trackedByDate]);
        $projectionService = new AnnualWorkspaceProjectionService(trackedWorkTimeProvider: $trackedProvider);
        $repo = $this->createInMemoryWorkspaceRepo([2025 => $snap2025, 2026 => $snap2026]);
        $clock = $this->fixedClock('2026-05-15');

        $adapter = new ReportingStaffBalanceProjectionAdapter(
            workspaceRepository: $repo,
            projectionService: $projectionService,
            clock: $clock,
            trackedWorkTimeProvider: $trackedProvider,
        );

        $hubSummary = $adapter->projectForStaff($facility, $staffId, $clock->today(), [2025 => $snap2025, 2026 => $snap2026]);
        self::assertNotNull($hubSummary);

        $period = $facility->annualSummaryCutoffDate->resolvePeriodForDate($clock->today());
        $annualEmp = $projectionService->projectPeriod(
            period: $period,
            primarySnapshot: $snap2026,
            snapshotsByYear: [2025 => $snap2025, 2026 => $snap2026],
            useTrackedTime: true,
            timeTrackingEnabled: true,
            today: $clock->today(),
        )->findEmployee($staffId);
        self::assertNotNull($annualEmp);

        // Leave: 28 + 2 (additionalLeaveDays!) + 3 (carryover) - 1 (Urlaub Mon) = 32.0
        self::assertSame(32.0, $hubSummary->remainingLeaveDays);
        self::assertSame($annualEmp->endAccounts->vacationDays, $hubSummary->remainingLeaveDays);
        // Overtime: +60 carryover + 120 credit + 60 tracked Tue = +240m (+04:00)
        self::assertSame(240, $hubSummary->overtimeBalanceMinutes);
        self::assertSame('+04:00', $hubSummary->overtimeBalanceFormatted);
        self::assertSame($annualEmp->endOvertimeBalance->toInt(), $hubSummary->overtimeBalanceMinutes);

        // Also verify WorkspaceAbsenceSupport fallback handles additionalLeaveDays + 24:00 block without crashing
        $snapMidnight = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: 'Kita Fallback',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            staffMembers: [$staff],
            weeks: [
                new WeekScheduleRecord(19, [], [
                    new EmployeeWeekRecord($staffId, [
                        1 => new DayEntryRecord(1, new ShiftBlockRecord(16, 0, 24, 0)),
                    ]),
                ]),
            ],
        );
        $support = new WorkspaceAbsenceSupport(
            workspaceRepository: $repo,
            absenceRequestRepository: $this->createStub(AbsenceRequestRepositoryInterface::class),
        );
        $fallbackBalances = $support->calculateStaffBalances($facility, $snapMidnight, $staff);
        self::assertSame(33.0, $fallbackBalances['remainingLeaveDays']);
    }

    public function testS216DailyMaxWorkYouthNightWeekendDstRestPerDayMinorAndMidnightEnd(): void
    {
        $validator = new ShiftValidator();
        $checker = new CrossWeekRestPeriodChecker();
        $known = ['Testperson A'];

        // 1) Adult > 10h net (07:00-18:00 = 660m - 45m = 615m > 600m) -> MaxDailyWorkTimeExceeded
        $adultOver10h = new EmployeeWeekDraft('Testperson A', [
            new DailyShiftDraft(firstBlock: ShiftBlockInput::fromStrings('07:00', '18:00')),
            new DailyShiftDraft(),
            new DailyShiftDraft(),
            new DailyShiftDraft(),
            new DailyShiftDraft(),
        ]);
        $adultOverResult = $validator->validate($adultOver10h, $known);
        self::assertTrue($adultOverResult->hasCode(ShiftValidationErrorCode::MaxDailyWorkTimeExceeded));

        // Adult exact 10h net (07:00-17:45 = 645m - 45m = 600m) -> valid!
        $adultExact10h = new EmployeeWeekDraft('Testperson A', [
            new DailyShiftDraft(firstBlock: ShiftBlockInput::fromStrings('07:00', '17:45')),
            new DailyShiftDraft(),
            new DailyShiftDraft(),
            new DailyShiftDraft(),
            new DailyShiftDraft(),
        ]);
        self::assertTrue($validator->validate($adultExact10h, $known)->isValid());

        // 2) Youth > 8h net (08:00-17:15 = 555m - 60m = 495m > 480m) -> MaxDailyWorkTimeExceeded
        $youthOver8h = new EmployeeWeekDraft('Testperson A', [
            new DailyShiftDraft(firstBlock: ShiftBlockInput::fromStrings('08:00', '17:15')),
            new DailyShiftDraft(),
            new DailyShiftDraft(),
            new DailyShiftDraft(),
            new DailyShiftDraft(),
        ]);
        self::assertTrue($validator->validate($youthOver8h, $known, isYouth: true)->hasCode(ShiftValidationErrorCode::MaxDailyWorkTimeExceeded));

        // Youth night (< 06:00 or > 20:00) & weekend (Sat/Sun)
        $youthNightAndWeekend = new EmployeeWeekDraft('Testperson A', [
            new DailyShiftDraft(firstBlock: ShiftBlockInput::fromStrings('05:30', '12:00')),
            new DailyShiftDraft(firstBlock: ShiftBlockInput::fromStrings('14:00', '20:30')),
            new DailyShiftDraft(),
            new DailyShiftDraft(),
            new DailyShiftDraft(),
            new DailyShiftDraft(firstBlock: ShiftBlockInput::fromStrings('08:00', '12:00')),
            new DailyShiftDraft(),
        ]);
        $youthNWRes = $validator->validate($youthNightAndWeekend, $known, isYouth: true);
        self::assertTrue($youthNWRes->hasCode(ShiftValidationErrorCode::YouthNightWorkViolation));
        self::assertTrue($youthNWRes->hasCode(ShiftValidationErrorCode::YouthWeekendWorkViolation));

        // 3) DST spring-forward: KW 13 2026 starts Mon 2026-03-23; Sat 2026-03-28 22:00 CET -> Sun 2026-03-29 09:00 CEST = 10h00m (< 11h ArbZG!)
        $dstSpringDraft = new EmployeeWeekDraft('Testperson A', [
            new DailyShiftDraft(),
            new DailyShiftDraft(),
            new DailyShiftDraft(),
            new DailyShiftDraft(),
            new DailyShiftDraft(),
            new DailyShiftDraft(firstBlock: ShiftBlockInput::fromStrings('14:00', '22:00')),
            new DailyShiftDraft(firstBlock: ShiftBlockInput::fromStrings('09:00', '15:00')),
        ]);
        $dstRes = $validator->validate(
            draft: $dstSpringDraft,
            knownEmployeeNames: $known,
            weekStartDate: new \DateTimeImmutable('2026-03-23', new \DateTimeZone('Europe/Berlin')),
        );
        self::assertTrue($dstRes->hasCode(ShiftValidationErrorCode::RestPeriodViolation));
        self::assertStringContainsString('10:00', $dstRes->errors[0]->message);

        // 4) Per-day 18th birthday on Tue: dailyIsMinor = [1 => true, 2..7 => false]
        // Wed 20:00 -> Thu 07:30 = 11h30m (adult 11h -> OK, NOT false 12h youth violation!)
        $birthdayDraft = new EmployeeWeekDraft('Testperson A', [
            new DailyShiftDraft(firstBlock: ShiftBlockInput::fromStrings('08:00', '16:00')),
            new DailyShiftDraft(firstBlock: ShiftBlockInput::fromStrings('08:00', '16:00')),
            new DailyShiftDraft(firstBlock: ShiftBlockInput::fromStrings('12:00', '20:00')),
            new DailyShiftDraft(firstBlock: ShiftBlockInput::fromStrings('07:30', '15:30')),
            new DailyShiftDraft(),
        ]);
        $birthdayRes = $validator->validate(
            draft: $birthdayDraft,
            knownEmployeeNames: $known,
            isYouth: true,
            dailyIsMinor: [1 => true, 2 => false, 3 => false, 4 => false, 5 => false, 6 => false, 7 => false],
        );
        self::assertTrue($birthdayRes->isValid());

        // 5) 24:00 end time in CrossWeekRestPeriodChecker does NOT crash and enforces exact 1440m boundary!
        $staffId = StaffId::fromString('019529b0-0000-7000-8000-000000000116');
        $prevWeekMidnightRow = new EmployeeWeekRecord($staffId, [
            7 => new DayEntryRecord(7, new ShiftBlockRecord(18, 0, 24, 0)),
        ]);
        [$endMinutes, $lastDay] = $checker->extractPreviousWeekLastShiftEndMinutes($prevWeekMidnightRow, true);
        self::assertSame(1440, $endMinutes);
        self::assertSame(7, $lastDay);

        [$endTimeFallback, $lastDayFallback] = $checker->extractPreviousWeekLastShiftEnd($prevWeekMidnightRow, true);
        self::assertEquals(new TimeOfDay(23, 59), $endTimeFallback);
        self::assertSame(7, $lastDayFallback);

        // Sun 24:00 -> Mon 10:59 = 659m (< 660m ArbZG -> violation); Sun 24:00 -> Mon 11:00 = 660m (exact -> OK)
        $midnightViolation = $checker->evaluate(
            previousWeekLastDayEnd: null,
            previousWeekLastDayOfWeek: 7,
            mondayEarliestStartMinutes: (10 * 60) + 59,
            isYouth: false,
            previousWeekLastDayEndMinutes: 1440,
            weekStartDate: new \DateTimeImmutable('2026-05-04', new \DateTimeZone('Europe/Berlin')),
        );
        self::assertNotNull($midnightViolation);
        self::assertSame(ShiftValidationErrorCode::RestPeriodViolation, $midnightViolation->code);
        self::assertStringContainsString('10:59', $midnightViolation->message);

        $midnightOk = $checker->evaluate(
            previousWeekLastDayEnd: null,
            previousWeekLastDayOfWeek: 7,
            mondayEarliestStartMinutes: 11 * 60,
            isYouth: false,
            previousWeekLastDayEndMinutes: 1440,
            weekStartDate: new \DateTimeImmutable('2026-05-04', new \DateTimeZone('Europe/Berlin')),
        );
        self::assertNull($midnightOk);

        // Cross-week DST spring-forward: prev Sun 2026-03-29 22:00 -> Mon 2026-03-30 08:30 = 10h30m (< 11h)
        $crossWeekDst = $checker->evaluate(
            previousWeekLastDayEnd: new TimeOfDay(22, 0),
            previousWeekLastDayOfWeek: 7,
            mondayEarliestStartMinutes: (8 * 60) + 30,
            isYouth: false,
            weekStartDate: new \DateTimeImmutable('2026-03-30', new \DateTimeZone('Europe/Berlin')),
        );
        self::assertNotNull($crossWeekDst);
        self::assertStringContainsString('10:30', $crossWeekDst->message);
    }

    public function testS217TimeOnlyNonFlextimeDashboardAndCompletelyUnpunchedPastWeek(): void
    {
        $utc = new \DateTimeZone('UTC');
        $liveCalc = new LiveDayWorkSummaryCalculator();

        // 1) Dashboard for Time-Only non-flextime staff: 08:00-16:30 (30m break = 480m net) vs 480m contract target -> 00:00 delta!
        $state = new PunchState(
            status: PunchSessionStatus::CheckedOut,
            segments: [new TimeInterval(new \DateTimeImmutable('2026-05-04 08:00:00', $utc), new \DateTimeImmutable('2026-05-04 16:30:00', $utc))],
            breaks: [new TimeInterval(new \DateTimeImmutable('2026-05-04 12:00:00', $utc), new \DateTimeImmutable('2026-05-04 12:30:00', $utc))],
        );
        $summary = $liveCalc->calculate(
            state: $state,
            now: new \DateTimeImmutable('2026-05-04 16:30:00', $utc),
            isMinor: false,
            breakMode: BreakCalculationMode::MinuteExact,
            isTimeOnlyProfile: true,
            contractDailyTargetNetMinutes: 480,
        );
        self::assertSame('Tages-Soll (Vertrag): 08:00', $summary->plannedWindowLabel);
        self::assertSame(480, $summary->plannedTargetNetMinutes);
        self::assertSame(0, $summary->overtimeDeltaMinutes);

        // 2) Completely unpunched past active week for Time-Only staff -> full contract Soll (40:00) & -40:00 Delta, future weeks stay 00:00!
        $facilityId = FacilityId::fromString('019529b0-0000-7000-8000-000000000017');
        $staffId = StaffId::fromString('019529b0-0000-7000-8000-000000000117');
        $timeOnlyStaff = new StaffMemberRecord(
            id: $staffId,
            displayName: 'Timo TimeOnly',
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
            sortOrder: 1,
            isActive: true,
            entryDate: '2026-05-04',
            isScheduledInRoster: false,
        );
        $snapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: 'Kita TimeOnly',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            staffMembers: [$timeOnlyStaff],
            weeks: [],
        );

        $projectionService = new AnnualWorkspaceProjectionService(trackedWorkTimeProvider: $this->createTrackedProvider([]));
        $emp = $projectionService->project(
            $snapshot,
            useTrackedTime: true,
            timeTrackingEnabled: true,
            today: new \DateTimeImmutable('2026-05-11', $utc), // Mon of KW 20 -> KW 19 (2026-05-04..08) is fully in the past, KW 20+ are future!
        )->findEmployee($staffId);
        self::assertNotNull($emp);

        self::assertFalse($emp->weeklyResults['2026-19']->isEmptyWeek);
        self::assertSame(2400, $emp->weeklyResults['2026-19']->weeklyTarget->toInt());
        self::assertSame(0, $emp->weeklyResults['2026-19']->weeklyActual->toInt());
        self::assertSame(-2400, $emp->weeklyResults['2026-19']->weeklyDelta->toInt());
        // Future KW 20 remains empty (00:00)
        self::assertTrue($emp->weeklyResults['2026-20']->isEmptyWeek);
        self::assertSame(0, $emp->weeklyResults['2026-20']->weeklyTarget->toInt());
    }

    public function testS218PartTimeEvenFreiOnRegularDayOffPreservesDivisor(): void
    {
        $calculator = new WeeklyBalanceCalculator();

        // 32h / 4d Even: Mon "Urlaub", Tue-Thu 8h net each, Fri "Frei" -> effectiveWorkdays stays 4 (08:00/day), 0 phantom overtime!
        $res1 = $calculator->calculate(new WeeklyCalculationInput(
            baseWorkdays: 4,
            contractWeeklyHours: 32.0,
            days: [
                new DailyShiftEntry(note: 'Urlaub'),
                new DailyShiftEntry(firstBlock: TimeRange::fromStrings('08:00', '16:30')),
                new DailyShiftEntry(firstBlock: TimeRange::fromStrings('08:00', '16:30')),
                new DailyShiftEntry(firstBlock: TimeRange::fromStrings('08:00', '16:30')),
                new DailyShiftEntry(note: 'Frei'),
            ],
            isYouth: false,
            breakMode: BreakCalculationMode::MinuteExact,
        ));

        self::assertSame(4, $res1->effectiveWorkdays);
        self::assertSame(480, $res1->dailyTargets[0]->toInt());
        self::assertSame(1920, $res1->weeklyTarget->toInt());
        self::assertSame(1920, $res1->weeklyActual->toInt());
        self::assertSame(0, $res1->weeklyDelta->toInt());

        // 32h / 4d Even with TWO "Frei" days (Thu + Fri): min(4, 5 - 2) = 3 -> 10h40m (640m) per day
        $res2 = $calculator->calculate(new WeeklyCalculationInput(
            baseWorkdays: 4,
            contractWeeklyHours: 32.0,
            days: [
                new DailyShiftEntry(note: 'Urlaub'),
                new DailyShiftEntry(firstBlock: TimeRange::fromStrings('08:00', '16:30')),
                new DailyShiftEntry(firstBlock: TimeRange::fromStrings('08:00', '16:30')),
                new DailyShiftEntry(note: 'Frei'),
                new DailyShiftEntry(note: 'Frei'),
            ],
            isYouth: false,
            breakMode: BreakCalculationMode::MinuteExact,
        ));

        self::assertSame(3, $res2->effectiveWorkdays);
        self::assertSame(640, $res2->dailyTargets[0]->toInt());
    }

    public function testS219TrailingBoundaryOvertimeCreditAndNetTimePartialVacationDeduction(): void
    {
        $facilityId = FacilityId::fromString('019529b0-0000-7000-8000-000000000019');
        $staffId = StaffId::fromString('019529b0-0000-7000-8000-000000000119');

        // 1) Year-end trailing boundary credit dated 2025-12-29 (ISO 2026-W01, after 2025-W52 Sun 2025-12-28)
        $credit = new OvertimeCreditRecord(
            id: '019529b0-0000-7000-8000-00000000c019',
            facilityId: $facilityId->toString(),
            staffId: $staffId->toString(),
            creditDate: '2025-12-29',
            minutes: 120,
            reasonPreset: 'Jahresabschluss',
            reason: 'Inventur zwischen den Jahren',
            grantedByUserId: 'user-1',
            grantedByName: 'Leitung Test',
            grantedAt: new \DateTimeImmutable('2025-12-29 14:00:00', new \DateTimeZone('UTC')),
        );
        $snap2025 = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2025,
            facilityName: 'Kita S219',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            staffMembers: [$this->createStaff($staffId, 'Berta Boundary')],
            weeks: [],
            overtimeCredits: [$credit],
        );
        $emp2025 = (new AnnualWorkspaceProjectionService())->project($snap2025)->findEmployee($staffId);
        self::assertNotNull($emp2025);

        // W01..W52 MUST NOT be inflated by +120m!
        self::assertSame(0, $emp2025->weeklyResults['2025-01']->newOvertimeBalance->toInt());
        self::assertSame(0, $emp2025->weeklyResults['2025-52']->newOvertimeBalance->toInt());
        // End-of-year balance & total credit MUST include the trailing +120m!
        self::assertSame(120, $emp2025->endOvertimeBalance->toInt());
        self::assertSame(120, $emp2025->totalOvertimeCreditTime->toInt());

        // 2) Partial work on full "Urlaub" day: 08:00-15:30 (450m gross -> 30m statutory break -> 420m net) on 480m target
        // Deduction = (480 - 420) / 480 = 0.125 (remaining = 30.0 - 0.125 = 29.88 rounded to 2dp, NOT 29.94 from gross 0.0625!)
        $calc = new WeeklyBalanceCalculator();
        $res = $calc->calculate(new WeeklyCalculationInput(
            baseWorkdays: 5,
            contractWeeklyHours: 40.0,
            days: [
                new DailyShiftEntry(firstBlock: TimeRange::fromStrings('08:00', '15:30'), note: 'Urlaub'),
                new DailyShiftEntry(firstBlock: TimeRange::fromStrings('08:00', '16:30')),
                new DailyShiftEntry(firstBlock: TimeRange::fromStrings('08:00', '16:30')),
                new DailyShiftEntry(firstBlock: TimeRange::fromStrings('08:00', '16:30')),
                new DailyShiftEntry(firstBlock: TimeRange::fromStrings('08:00', '16:30')),
            ],
            isYouth: false,
            breakMode: BreakCalculationMode::MinuteExact,
            previousAccounts: new RollingAccounts(vacationDays: 30.0, azvDays: 0.0, regenerationDays: 0.0),
        ));

        self::assertSame(29.88, $res->accounts->vacationDays);
    }

    private function createStaff(StaffId $id, string $name): StaffMemberRecord
    {
        return new StaffMemberRecord(
            id: $id,
            displayName: $name,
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
            sortOrder: 1,
            isActive: true,
        );
    }

    private function sliceToSummary(StaffId $staffId, MidnightSplitDaySlice $slice): TrackedDaySummary
    {
        $b1 = $slice->workBlocks[0];
        $b2 = $slice->workBlocks[1] ?? null;

        return new TrackedDaySummary(
            date: $slice->dateIso,
            staffId: $staffId,
            checkInHour: $b1->startHour,
            checkInMinute: $b1->startMinute,
            checkOutHour: $b1->endHour,
            checkOutMinute: $b1->endMinute,
            recordedBreakMinutes: $slice->recordedBreakMinutes,
            effectiveBreakMinutes: $slice->effectiveBreakMinutes,
            netMinutes: $slice->netMinutes,
            wasRetroactivelyEdited: false,
            confirmationStatus: 'confirmed',
            secondBlockStartHour: $b2?->startHour,
            secondBlockStartMinute: $b2?->startMinute,
            secondBlockEndHour: $b2?->endHour,
            secondBlockEndMinute: $b2?->endMinute,
            allBlocks: $slice->workBlocks,
            grossMinutes: $slice->grossMinutes,
        );
    }

    private function makeTrackedDay(
        string $dateIso,
        StaffId $staffId,
        int $inH,
        int $inM,
        int $outH,
        int $outM,
        int $breakMinutes,
        int $netMinutes,
    ): TrackedDaySummary {
        return new TrackedDaySummary(
            date: $dateIso,
            staffId: $staffId,
            checkInHour: $inH,
            checkInMinute: $inM,
            checkOutHour: $outH,
            checkOutMinute: $outM,
            recordedBreakMinutes: $breakMinutes,
            effectiveBreakMinutes: $breakMinutes,
            netMinutes: $netMinutes,
            wasRetroactivelyEdited: false,
            confirmationStatus: 'confirmed',
            grossMinutes: $netMinutes + $breakMinutes,
        );
    }

    /**
     * @param array<string, array<string, TrackedDaySummary>> $data
     */
    private function createTrackedProvider(array $data, ?int &$batchQueryCount = null): TrackedWorkTimeProviderInterface
    {
        return new class($data, $batchQueryCount) implements TrackedWorkTimeProviderInterface {
            /**
             * @param array<string, array<string, TrackedDaySummary>> $data
             */
            public function __construct(
                private readonly array $data,
                private ?int &$batchQueryCount,
            ) {
            }

            public function findConfirmedOrActiveInDateRange(
                FacilityId $facilityId,
                \DateTimeImmutable $fromDate,
                \DateTimeImmutable $toDate,
            ): array {
                if ($this->batchQueryCount !== null) {
                    ++$this->batchQueryCount;
                }

                $fromIso = $fromDate->format('Y-m-d');
                $toIso = $toDate->format('Y-m-d');
                $filtered = [];
                foreach ($this->data as $staffKey => $byDate) {
                    foreach ($byDate as $dateIso => $summary) {
                        if ($dateIso >= $fromIso && $dateIso <= $toIso) {
                            $filtered[$staffKey][$dateIso] = $summary;
                        }
                    }
                }

                return $filtered;
            }

            public function findOpenBeforeDateForFacility(
                FacilityId $facilityId,
                \DateTimeImmutable $beforeDate,
                ?\DateTimeImmutable $now = null,
            ): array {
                return [];
            }
        };
    }

    /**
     * @param array<int, WorkspaceSnapshot> $snapshotsByYear
     */
    private function createInMemoryWorkspaceRepo(array $snapshotsByYear): PlanningWorkspaceRepositoryInterface
    {
        return new readonly class($snapshotsByYear) implements PlanningWorkspaceRepositoryInterface {
            /**
             * @param array<int, WorkspaceSnapshot> $snapshotsByYear
             */
            public function __construct(private array $snapshotsByYear)
            {
            }

            public function load(FacilityId $facilityId, int $planningYear): ?WorkspaceSnapshot
            {
                return $this->snapshotsByYear[$planningYear] ?? null;
            }

            public function save(WorkspaceSnapshot $snapshot): void
            {
            }

            public function hasWorkspace(FacilityId $facilityId, int $planningYear): bool
            {
                return isset($this->snapshotsByYear[$planningYear]);
            }

            public function isDirty(FacilityId $facilityId, int $planningYear): bool
            {
                return false;
            }

            public function delete(FacilityId $facilityId, int $planningYear): void
            {
            }
        };
    }

    private function fixedClock(string $dateIso): ClockInterface
    {
        return new readonly class($dateIso) implements ClockInterface {
            public function __construct(private string $dateIso)
            {
            }

            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable($this->dateIso.' 10:00:00', new \DateTimeZone('UTC'));
            }

            public function today(): \DateTimeImmutable
            {
                return new \DateTimeImmutable($this->dateIso.' 00:00:00', new \DateTimeZone('UTC'));
            }
        };
    }

    private function createActor(FacilityId $facilityId): AuthenticatedActorInterface
    {
        return new readonly class($facilityId) implements AuthenticatedActorInterface {
            public function __construct(private FacilityId $facilityId)
            {
            }

            public function getActorUserId(): UserId
            {
                return UserId::fromString('019529b0-0000-7000-8000-000000000901');
            }

            public function getEmail(): string
            {
                return 'leitung-29b@example.test';
            }

            public function getDisplayName(): string
            {
                return 'Leitung 29B';
            }

            public function getPrimaryRole(): UserRole
            {
                return UserRole::Leitung;
            }

            public function highestRole(): UserRole
            {
                return UserRole::Leitung;
            }

            public function getFacilityId(): FacilityId
            {
                return $this->facilityId;
            }

            public function carrierId(): ?CarrierId
            {
                return null;
            }

            public function getLinkedStaffId(): ?StaffId
            {
                return null;
            }

            public function getAllowedAreaIds(): array
            {
                return [];
            }

            public function effectivePermissions(): array
            {
                return RoleDefaultPermissions::forRole(UserRole::Leitung);
            }

            public function hasEffectivePermission(Permission $permission): bool
            {
                return in_array($permission, $this->effectivePermissions(), true);
            }

            public function isActive(): bool
            {
                return true;
            }

            public function isSuperAdmin(): bool
            {
                return false;
            }

            public function isSystemAdmin(): bool
            {
                return false;
            }

            public function getPreferredStartPage(): StartPagePreference
            {
                return StartPagePreference::RoleDefault;
            }

            public function getPreferredWorkLocation(): WorkLocation
            {
                return WorkLocation::OnSite;
            }

            public function isKioskRemoteToggleAllowed(): bool
            {
                return false;
            }
        };
    }
}
