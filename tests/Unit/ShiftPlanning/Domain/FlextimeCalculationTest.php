<?php

declare(strict_types=1);

namespace App\Tests\Unit\ShiftPlanning\Domain;

use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityType;
use App\Contracts\TimeTracking\TrackedDaySummary;
use App\Contracts\TimeTracking\TrackedWorkTimeProviderInterface;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\Reporting\Application\Projection\AnnualWorkspaceProjectionService;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\FlextimeConfig;
use App\SharedKernel\Domain\FlextimeDayRule;
use App\SharedKernel\Domain\StaffId;
use PHPUnit\Framework\TestCase;

final class FlextimeCalculationTest extends TestCase
{
    public function testFullFlextimeAutomaticallyBillsTrackedTimeEvenInScheduleModeAndHandlesAbsencesAndGleittag(): void
    {
        $facilityId = FacilityId::fromString('0195b6a0-0000-7000-8000-000000006101');
        $staffId = StaffId::fromString('0195b6a0-0000-7000-8000-000000006102');

        // FullFlextime: 40h / 5 days => 08:00 (480 min) contractual daily target
        $staff = new StaffMemberRecord(
            id: $staffId,
            displayName: 'Leitung Gleitzeit',
            personnelNumber: 'G-01',
            areaId: null,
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
            flextimeConfig: FlextimeConfig::fullFlextime(),
        );

        // KW 20 / 2026: Mon 2026-05-11 .. Fri 2026-05-15
        // Mon: tracked 08:00-17:00 with 30 min break => 510 min net (+30 min vs 480)
        // Tue: U (Urlaub) without shift times => 480 min credited, +/- 0 delta, -1 leave day
        // Wed: K (Krank) without shift times => 480 min credited, +/- 0 delta, +1 K counter
        // Thu: tracked 08:00-17:30 with 30 min break => 540 min net (+60 min vs 480)
        // Fri: Gleittag (no punch, note 'Mehrzeit') => 0 min net (-480 min vs 480)
        // Weekly total: Target 2400 min (40h), Actual 510+480+480+540+0 = 2010 min => Delta -390 min (-06:30)
        $week = new WeekScheduleRecord(
            weekNumber: 20,
            employeeRows: [
                new EmployeeWeekRecord(
                    staffId: $staffId,
                    days: [
                        2 => new DayEntryRecord(dayOfWeek: 2, dayNote: 'U'),
                        3 => new DayEntryRecord(dayOfWeek: 3, dayNote: 'K'),
                        5 => new DayEntryRecord(dayOfWeek: 5, dayNote: 'Mehrzeit'),
                    ],
                ),
            ],
        );

        $snapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: 'Kita Gleitzeit',
            facilityType: FacilityType::Kita->value,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [],
            staffMembers: [$staff],
            weeks: [$week],
        );

        $trackedProvider = $this->makeTrackedProvider([
            $staffId->toString() => [
                '2026-05-11' => new TrackedDaySummary(
                    date: '2026-05-11',
                    staffId: $staffId,
                    checkInHour: 8,
                    checkInMinute: 0,
                    checkOutHour: 17,
                    checkOutMinute: 0,
                    recordedBreakMinutes: 30,
                    effectiveBreakMinutes: 30,
                    netMinutes: 510,
                    wasRetroactivelyEdited: false,
                    confirmationStatus: 'confirmed',
                ),
                '2026-05-14' => new TrackedDaySummary(
                    date: '2026-05-14',
                    staffId: $staffId,
                    checkInHour: 8,
                    checkInMinute: 0,
                    checkOutHour: 17,
                    checkOutMinute: 30,
                    recordedBreakMinutes: 30,
                    effectiveBreakMinutes: 30,
                    netMinutes: 540,
                    wasRetroactivelyEdited: false,
                    confirmationStatus: 'confirmed',
                ),
            ],
        ]);

        $service = new AnnualWorkspaceProjectionService(trackedWorkTimeProvider: $trackedProvider);

        // Even when facility global source is Schedule (useTrackedTime: false), timeTrackingEnabled: true
        // MUST automatically bill tracked time on flextime days!
        $projection = $service->project(
            snapshot: $snapshot,
            useTrackedTime: false,
            timeTrackingEnabled: true,
        );

        $emp = $projection->findEmployee($staffId);
        self::assertNotNull($emp);
        self::assertSame(2400, $emp->totalTargetTime->toInt());
        self::assertSame(2010, $emp->totalNetTime->toInt());
        self::assertSame(-390, $emp->endOvertimeBalance->toInt());
        self::assertSame(29.0, $emp->endAccounts->vacationDays);
        self::assertSame(1, $emp->annualCounters->krank);

        // Per-day deltas match WeeklyBalanceCalculator exactly
        self::assertTrue($emp->daysByIsoDate['2026-05-11']->trackedTimeUsed);
        self::assertSame(30, $emp->daysByIsoDate['2026-05-11']->dailyDelta->toInt());
        self::assertSame(0, $emp->daysByIsoDate['2026-05-12']->dailyDelta->toInt());
        self::assertSame(0, $emp->daysByIsoDate['2026-05-13']->dailyDelta->toInt());
        self::assertSame(60, $emp->daysByIsoDate['2026-05-14']->dailyDelta->toInt());
        self::assertSame(-480, $emp->daysByIsoDate['2026-05-15']->dailyDelta->toInt());
    }

    public function testHybridFlextimeBillsTrackedTimeOnFlextimeDayWhileKeepingFixedShiftUnchangedInScheduleMode(): void
    {
        $facilityId = FacilityId::fromString('0195b6a0-0000-7000-8000-000000006201');
        $staffId = StaffId::fromString('0195b6a0-0000-7000-8000-000000006202');

        $hybrid = FlextimeConfig::hybrid([
            FlextimeDayRule::fixed('rule-it', 3, 'IT'),
        ]);

        $staff = new StaffMemberRecord(
            id: $staffId,
            displayName: 'Hybrid Fachkraft',
            personnelNumber: 'H-02',
            areaId: null,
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
            flextimeConfig: $hybrid,
        );

        // Mon/Tue/Thu/Fri: Fixed shifts 08:00-16:30 (8h net after 30m break)
        // Wed: Flextime day (IT) - tracked 09:00-18:00 (8.5h net = +30m)
        // Mon ALSO has a tracked punch of 07:30-16:30, which must NOT override the fixed shift in Schedule mode!
        $week = new WeekScheduleRecord(
            weekNumber: 20,
            employeeRows: [
                new EmployeeWeekRecord(
                    staffId: $staffId,
                    days: [
                        1 => new DayEntryRecord(dayOfWeek: 1, block1: new ShiftBlockRecord(8, 0, 16, 30)),
                        2 => new DayEntryRecord(dayOfWeek: 2, block1: new ShiftBlockRecord(8, 0, 16, 30)),
                        3 => new DayEntryRecord(dayOfWeek: 3, isFlextimeDay: true, flextimeLabel: 'IT'),
                        4 => new DayEntryRecord(dayOfWeek: 4, block1: new ShiftBlockRecord(8, 0, 16, 30)),
                        5 => new DayEntryRecord(dayOfWeek: 5, block1: new ShiftBlockRecord(8, 0, 16, 30)),
                    ],
                ),
            ],
        );

        $snapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: 'Kita Hybrid',
            facilityType: FacilityType::Kita->value,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [],
            staffMembers: [$staff],
            weeks: [$week],
        );

        $trackedProvider = $this->makeTrackedProvider([
            $staffId->toString() => [
                '2026-05-11' => new TrackedDaySummary(
                    date: '2026-05-11',
                    staffId: $staffId,
                    checkInHour: 7,
                    checkInMinute: 30,
                    checkOutHour: 16,
                    checkOutMinute: 30,
                    recordedBreakMinutes: 30,
                    effectiveBreakMinutes: 30,
                    netMinutes: 510,
                    wasRetroactivelyEdited: false,
                    confirmationStatus: 'confirmed',
                ),
                '2026-05-13' => new TrackedDaySummary(
                    date: '2026-05-13',
                    staffId: $staffId,
                    checkInHour: 9,
                    checkInMinute: 0,
                    checkOutHour: 18,
                    checkOutMinute: 0,
                    recordedBreakMinutes: 30,
                    effectiveBreakMinutes: 30,
                    netMinutes: 510,
                    wasRetroactivelyEdited: false,
                    confirmationStatus: 'confirmed',
                ),
            ],
        ]);

        $service = new AnnualWorkspaceProjectionService(trackedWorkTimeProvider: $trackedProvider);
        $projection = $service->project(
            snapshot: $snapshot,
            useTrackedTime: false,
            timeTrackingEnabled: true,
        );

        $emp = $projection->findEmployee($staffId);
        self::assertNotNull($emp);
        // Monday fixed shift stays 480 net (not overridden by tracked 510 in Schedule mode)
        self::assertFalse($emp->daysByIsoDate['2026-05-11']->trackedTimeUsed);
        self::assertSame(480, $emp->daysByIsoDate['2026-05-11']->netTime->toInt());
        // Wednesday flextime day automatically bills tracked 510 net (+30 min)
        self::assertTrue($emp->daysByIsoDate['2026-05-13']->trackedTimeUsed);
        self::assertSame(510, $emp->daysByIsoDate['2026-05-13']->netTime->toInt());
        self::assertSame('Gleitzeit: IT', $emp->daysByIsoDate['2026-05-13']->resolvedTimesheetRemark);
        self::assertSame(30, $emp->endOvertimeBalance->toInt());
    }

    /**
     * @param array<string, array<string, TrackedDaySummary>> $map
     */
    private function makeTrackedProvider(array $map): TrackedWorkTimeProviderInterface
    {
        return new readonly class($map) implements TrackedWorkTimeProviderInterface {
            /**
             * @param array<string, array<string, TrackedDaySummary>> $map
             */
            public function __construct(private array $map)
            {
            }

            public function findConfirmedOrActiveInDateRange(
                FacilityId $facilityId,
                \DateTimeImmutable $fromDate,
                \DateTimeImmutable $toDate,
            ): array {
                return $this->map;
            }

            public function findOpenBeforeDateForFacility(FacilityId $facilityId, \DateTimeImmutable $beforeDate, ?\DateTimeImmutable $now = null): array
            {
                return [];
            }
        };
    }
}
