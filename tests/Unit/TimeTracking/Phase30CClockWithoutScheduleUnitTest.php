<?php

declare(strict_types=1);

namespace App\Tests\Unit\TimeTracking;

use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityType;
use App\Contracts\TimeTracking\TrackedDaySummary;
use App\Contracts\TimeTracking\TrackedWorkTimeProviderInterface;
use App\Contracts\Workspace\ContractPhaseRecord;
use App\Contracts\Workspace\DailyDistributionMode;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\StaffEmploymentResolver;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\Reporting\Application\Projection\AnnualWorkspaceProjectionService;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\IsoWeek;
use App\SharedKernel\Domain\StaffId;
use App\ShiftPlanning\Domain\AbsenceCodeCatalog;
use App\ShiftPlanning\Domain\BreakCalculationMode;
use App\TimeTracking\Domain\ClockTargetSource;
use App\TimeTracking\Domain\ContractualClockTargetResolver;
use App\TimeTracking\Domain\LiveDayWorkSummaryCalculator;
use App\TimeTracking\Domain\PunchSessionStatus;
use App\TimeTracking\Domain\PunchState;
use App\TimeTracking\Domain\TimeInterval;
use PHPUnit\Framework\TestCase;

final class Phase30CClockWithoutScheduleUnitTest extends TestCase
{
    private ContractualClockTargetResolver $resolver;
    private StaffEmploymentResolver $employmentResolver;
    private AbsenceCodeCatalog $catalog;
    private LiveDayWorkSummaryCalculator $liveCalculator;

    protected function setUp(): void
    {
        $this->resolver = new ContractualClockTargetResolver();
        $this->employmentResolver = new StaffEmploymentResolver();
        $this->catalog = new AbsenceCodeCatalog();
        $this->liveCalculator = new LiveDayWorkSummaryCalculator();
    }

    public function testEven5d30hWithoutScheduleShowsSixHoursMonToFriAndZeroDeltaWhenWorkingSixHours(): void
    {
        $staff = $this->createStaff(weeklyWorkDays: 5, weeklyHours: 30.0, mode: DailyDistributionMode::Even);
        $monday = new \DateTimeImmutable('2026-06-15', new \DateTimeZone('UTC'));
        $resolvedWeek = $this->employmentResolver->resolveWeeklyTargetForWeek($staff, $monday);
        $utc = new \DateTimeZone('UTC');

        $trackedSoFar = [];
        for ($day = 1; $day <= 5; ++$day) {
            $result = $this->resolver->resolve(
                staff: $staff,
                resolvedWeek: $resolvedWeek,
                activeDayOfWeek: $day,
                isoWeekLabel: 'KW 25',
                hasPlannedShiftToday: false,
                isFlextimeDay: false,
                catalog: $this->catalog,
                trackedNetMinutesByDay: $trackedSoFar,
                currentDayCreditedNetMinutes: 360,
                hasCurrentDayPunch: true,
            );

            self::assertSame(ClockTargetSource::ContractFallback, $result->targetSource, sprintf('Day %d must use contract fallback', $day));
            self::assertSame(360, $result->dailyTargetNetMinutes, sprintf('Day %d must target 06:00', $day));
            self::assertSame(ContractualClockTargetResolver::NOTE_CONTRACT_FALLBACK, $result->targetSourceNote);
            self::assertSame($day * 360, $result->weeklyProgress->workedMinutesThisWeek);
            self::assertSame(1800, $result->weeklyProgress->weeklyTargetMinutes);
            self::assertSame(($day * 360) - 1800, $result->weeklyProgress->weeklyBalanceMinutes);
            self::assertSame($day, $result->weeklyProgress->workedDaysCount);
            self::assertSame(5, $result->weeklyProgress->contractWorkdays);

            // Live summary on Day 5 working 6:00 net -> 00:00 delta, NOT +06:00!
            $dateStr = $monday->modify(sprintf('+%d days', $day - 1))->format('Y-m-d');
            $state = new PunchState(
                status: PunchSessionStatus::CheckedOut,
                segments: [
                    new TimeInterval(
                        new \DateTimeImmutable($dateStr.' 08:00:00', $utc),
                        new \DateTimeImmutable($dateStr.' 14:00:00', $utc),
                    ),
                ],
                breaks: [],
            );
            $summary = $this->liveCalculator->calculate(
                state: $state,
                now: new \DateTimeImmutable($dateStr.' 14:00:00', $utc),
                isMinor: false,
                breakMode: BreakCalculationMode::MinuteExact,
                plannedShift: null,
                contractDailyTargetNetMinutes: $result->dailyTargetNetMinutes,
                targetSource: $result->targetSource,
                targetSourceNote: $result->targetSourceNote,
            );
            self::assertSame('Tages-Soll (Vertrag): 06:00', $summary->plannedWindowLabel);
            self::assertSame(360, $summary->plannedTargetNetMinutes);
            self::assertSame(0, $summary->overtimeDeltaMinutes);
            self::assertSame('+00:00', $summary->overtimeDeltaFormatted());

            $trackedSoFar[$day] = 360;
        }
    }

    public function testEven5d30hSixthExtraDayFlipsToZeroTargetAndFullOvertime(): void
    {
        $staff = $this->createStaff(weeklyWorkDays: 5, weeklyHours: 30.0, mode: DailyDistributionMode::Even);
        $monday = new \DateTimeImmutable('2026-06-15', new \DateTimeZone('UTC'));
        $resolvedWeek = $this->employmentResolver->resolveWeeklyTargetForWeek($staff, $monday);
        $utc = new \DateTimeZone('UTC');

        // Mon-Fri 6:00 each = 30:00 -> clocking in on Saturday (Day 6) for 4:00
        $result = $this->resolver->resolve(
            staff: $staff,
            resolvedWeek: $resolvedWeek,
            activeDayOfWeek: 6,
            isoWeekLabel: 'KW 25',
            hasPlannedShiftToday: false,
            isFlextimeDay: false,
            catalog: $this->catalog,
            trackedNetMinutesByDay: [1 => 360, 2 => 360, 3 => 360, 4 => 360, 5 => 360],
            currentDayCreditedNetMinutes: 240,
            hasCurrentDayPunch: true,
        );

        self::assertSame(ClockTargetSource::ExtraDayOvertime, $result->targetSource);
        self::assertSame(0, $result->dailyTargetNetMinutes);
        self::assertSame(ContractualClockTargetResolver::NOTE_EXTRA_DAY_OVERTIME, $result->targetSourceNote);
        self::assertSame(2040, $result->weeklyProgress->workedMinutesThisWeek);
        self::assertSame(1800, $result->weeklyProgress->weeklyTargetMinutes);
        self::assertSame(240, $result->weeklyProgress->weeklyBalanceMinutes);
        self::assertSame('+04:00', $result->weeklyProgress->weeklyBalanceFormatted());
        self::assertSame(6, $result->weeklyProgress->workedDaysCount);
        self::assertSame(5, $result->weeklyProgress->contractWorkdays);

        $satState = new PunchState(
            status: PunchSessionStatus::CheckedOut,
            segments: [
                new TimeInterval(
                    new \DateTimeImmutable('2026-06-20 08:00:00', $utc),
                    new \DateTimeImmutable('2026-06-20 12:00:00', $utc),
                ),
            ],
            breaks: [],
        );
        $summary = $this->liveCalculator->calculate(
            state: $satState,
            now: new \DateTimeImmutable('2026-06-20 12:00:00', $utc),
            isMinor: false,
            breakMode: BreakCalculationMode::MinuteExact,
            plannedShift: null,
            contractDailyTargetNetMinutes: $result->dailyTargetNetMinutes,
            targetSource: $result->targetSource,
            targetSourceNote: $result->targetSourceNote,
        );
        self::assertSame('Kein Soll (Zusatztag)', $summary->plannedWindowLabel);
        self::assertSame(0, $summary->plannedTargetNetMinutes);
        self::assertSame(240, $summary->overtimeDeltaMinutes);
        self::assertSame('+04:00', $summary->overtimeDeltaFormatted());
    }

    public function testEven4d32hWithoutScheduleShowsEightHoursForDays1To4AndFlipsToZeroOnDay5(): void
    {
        $staff = $this->createStaff(weeklyWorkDays: 4, weeklyHours: 32.0, mode: DailyDistributionMode::Even);
        $monday = new \DateTimeImmutable('2026-06-15', new \DateTimeZone('UTC'));
        $resolvedWeek = $this->employmentResolver->resolveWeeklyTargetForWeek($staff, $monday);

        $tracked = [];
        for ($day = 1; $day <= 4; ++$day) {
            $res = $this->resolver->resolve(
                staff: $staff,
                resolvedWeek: $resolvedWeek,
                activeDayOfWeek: $day,
                isoWeekLabel: 'KW 25',
                hasPlannedShiftToday: false,
                isFlextimeDay: false,
                catalog: $this->catalog,
                trackedNetMinutesByDay: $tracked,
                currentDayCreditedNetMinutes: 480,
                hasCurrentDayPunch: true,
            );
            self::assertSame(ClockTargetSource::ContractFallback, $res->targetSource);
            self::assertSame(480, $res->dailyTargetNetMinutes);
            $tracked[$day] = 480;
        }

        // Day 5 (Fri): 4 days already worked -> flips to 00:00 (extra_day_overtime)
        $day5 = $this->resolver->resolve(
            staff: $staff,
            resolvedWeek: $resolvedWeek,
            activeDayOfWeek: 5,
            isoWeekLabel: 'KW 25',
            hasPlannedShiftToday: false,
            isFlextimeDay: false,
            catalog: $this->catalog,
            trackedNetMinutesByDay: $tracked,
            currentDayCreditedNetMinutes: 300,
            hasCurrentDayPunch: true,
        );
        self::assertSame(ClockTargetSource::ExtraDayOvertime, $day5->targetSource);
        self::assertSame(0, $day5->dailyTargetNetMinutes);
        self::assertSame(2220, $day5->weeklyProgress->workedMinutesThisWeek);
        self::assertSame(1920, $day5->weeklyProgress->weeklyTargetMinutes);
        self::assertSame(300, $day5->weeklyProgress->weeklyBalanceMinutes);
        self::assertSame(5, $day5->weeklyProgress->workedDaysCount);
        self::assertSame(4, $day5->weeklyProgress->contractWorkdays);
    }

    public function testEven4d32hJumpingInOnUnplannedWednesdayWhenMonTueThuFriArePlannedCountsAsExtraDay(): void
    {
        $staff = $this->createStaff(weeklyWorkDays: 4, weeklyHours: 32.0, mode: DailyDistributionMode::Even);
        $monday = new \DateTimeImmutable('2026-06-15', new \DateTimeZone('UTC'));
        $resolvedWeek = $this->employmentResolver->resolveWeeklyTargetForWeek($staff, $monday);

        // Mon & Tue already worked (480m each), Thu & Fri published shifts (480m each); Wed unplanned jump-in (240m)
        $wed = $this->resolver->resolve(
            staff: $staff,
            resolvedWeek: $resolvedWeek,
            activeDayOfWeek: 3,
            isoWeekLabel: 'KW 25',
            hasPlannedShiftToday: false,
            isFlextimeDay: false,
            catalog: $this->catalog,
            trackedNetMinutesByDay: [1 => 480, 2 => 480],
            plannedNetMinutesByDay: [1 => 480, 2 => 480, 4 => 480, 5 => 480],
            currentDayCreditedNetMinutes: 240,
            hasCurrentDayPunch: true,
        );

        self::assertSame(ClockTargetSource::ExtraDayOvertime, $wed->targetSource);
        self::assertSame(0, $wed->dailyTargetNetMinutes);
        // Weekly progress ONLY counts Mon + Tue + Wed actual (1200m), NEVER future unpunched Thu/Fri!
        self::assertSame(1200, $wed->weeklyProgress->workedMinutesThisWeek);
        self::assertSame(1920, $wed->weeklyProgress->weeklyTargetMinutes);
        self::assertSame(-720, $wed->weeklyProgress->weeklyBalanceMinutes);
        self::assertSame(3, $wed->weeklyProgress->workedDaysCount);
        self::assertSame(4, $wed->weeklyProgress->contractWorkdays);
    }

    public function testEven5d40hReachingWeeklyTargetInFourDaysFlipsFifthDayToExtraDayOvertime(): void
    {
        $staff = $this->createStaff(weeklyWorkDays: 5, weeklyHours: 40.0, mode: DailyDistributionMode::Even);
        $monday = new \DateTimeImmutable('2026-06-15', new \DateTimeZone('UTC'));
        $resolvedWeek = $this->employmentResolver->resolveWeeklyTargetForWeek($staff, $monday);

        // Mon-Thu worked 10h each = 40:00 (2400 min) already fulfilled!
        $fri = $this->resolver->resolve(
            staff: $staff,
            resolvedWeek: $resolvedWeek,
            activeDayOfWeek: 5,
            isoWeekLabel: 'KW 25',
            hasPlannedShiftToday: false,
            isFlextimeDay: false,
            catalog: $this->catalog,
            trackedNetMinutesByDay: [1 => 600, 2 => 600, 3 => 600, 4 => 600],
            currentDayCreditedNetMinutes: 180,
            hasCurrentDayPunch: true,
        );

        self::assertSame(ClockTargetSource::ExtraDayOvertime, $fri->targetSource);
        self::assertSame(0, $fri->dailyTargetNetMinutes);
        self::assertSame(2580, $fri->weeklyProgress->workedMinutesThisWeek);
        self::assertSame(2400, $fri->weeklyProgress->weeklyTargetMinutes);
        self::assertSame(180, $fri->weeklyProgress->weeklyBalanceMinutes);
    }

    public function testEven5d40hWorkingSlightlyOverMonToThuKeepsStandardEightHourTargetOnFriday(): void
    {
        $staff = $this->createStaff(weeklyWorkDays: 5, weeklyHours: 40.0, mode: DailyDistributionMode::Even);
        $monday = new \DateTimeImmutable('2026-06-15', new \DateTimeZone('UTC'));
        $resolvedWeek = $this->employmentResolver->resolveWeeklyTargetForWeek($staff, $monday);

        // Mon-Thu 08:30 (510 min) each = 34:00 (2040 min < 2400 min)
        $friEight = $this->resolver->resolve(
            staff: $staff,
            resolvedWeek: $resolvedWeek,
            activeDayOfWeek: 5,
            isoWeekLabel: 'KW 25',
            hasPlannedShiftToday: false,
            isFlextimeDay: false,
            catalog: $this->catalog,
            trackedNetMinutesByDay: [1 => 510, 2 => 510, 3 => 510, 4 => 510],
            currentDayCreditedNetMinutes: 480,
            hasCurrentDayPunch: true,
        );
        self::assertSame(ClockTargetSource::ContractFallback, $friEight->targetSource);
        self::assertSame(480, $friEight->dailyTargetNetMinutes);
        self::assertSame(2520, $friEight->weeklyProgress->workedMinutesThisWeek);
        self::assertSame(120, $friEight->weeklyProgress->weeklyBalanceMinutes);
        self::assertSame('+02:00', $friEight->weeklyProgress->weeklyBalanceFormatted());

        // Working 06:00 on Friday brings weekly balance to exact +00:00
        $friSix = $friEight->weeklyProgress->withCurrentDayCreditedNet(360);
        self::assertSame(2400, $friSix->workedMinutesThisWeek);
        self::assertSame(0, $friSix->weeklyBalanceMinutes);
        self::assertSame('+00:00', $friSix->weeklyBalanceFormatted());
    }

    public function testCustomFixedMonToThu8hFri0hWithoutSchedule(): void
    {
        $staff = $this->createStaff(
            weeklyWorkDays: 4,
            weeklyHours: 32.0,
            mode: DailyDistributionMode::CustomFixed,
            fixedWeekdayHours: [1 => 8.0, 2 => 8.0, 3 => 8.0, 4 => 8.0, 5 => 0.0],
        );
        $monday = new \DateTimeImmutable('2026-06-15', new \DateTimeZone('UTC'));
        $resolvedWeek = $this->employmentResolver->resolveWeeklyTargetForWeek($staff, $monday);

        $mon = $this->resolver->resolve(
            staff: $staff,
            resolvedWeek: $resolvedWeek,
            activeDayOfWeek: 1,
            isoWeekLabel: 'KW 25',
            hasPlannedShiftToday: false,
            isFlextimeDay: false,
            catalog: $this->catalog,
            currentDayCreditedNetMinutes: 480,
            hasCurrentDayPunch: true,
        );
        self::assertSame(ClockTargetSource::ContractFallback, $mon->targetSource);
        self::assertSame(480, $mon->dailyTargetNetMinutes);
        self::assertSame(1920, $mon->weeklyProgress->weeklyTargetMinutes);

        // Free Friday -> 00:00 target (FreeDay -> full +Mehrzeit)
        $fri = $this->resolver->resolve(
            staff: $staff,
            resolvedWeek: $resolvedWeek,
            activeDayOfWeek: 5,
            isoWeekLabel: 'KW 25',
            hasPlannedShiftToday: false,
            isFlextimeDay: false,
            catalog: $this->catalog,
            trackedNetMinutesByDay: [1 => 480, 2 => 480, 3 => 480, 4 => 480],
            currentDayCreditedNetMinutes: 240,
            hasCurrentDayPunch: true,
        );
        self::assertSame(ClockTargetSource::FreeDay, $fri->targetSource);
        self::assertSame(0, $fri->dailyTargetNetMinutes);
        self::assertSame(ContractualClockTargetResolver::NOTE_CUSTOM_FIXED_FREE_DAY, $fri->targetSourceNote);
        self::assertSame(2160, $fri->weeklyProgress->workedMinutesThisWeek);
        self::assertSame(1920, $fri->weeklyProgress->weeklyTargetMinutes);
        self::assertSame(240, $fri->weeklyProgress->weeklyBalanceMinutes);
    }

    public function testCustomFlexiblePool394hAssigns8hDays1To4And7h30Day5AndZeroDay6WithExactWeeklyTargetParity(): void
    {
        $staff = $this->createStaff(
            weeklyWorkDays: 5,
            weeklyHours: 39.4,
            mode: DailyDistributionMode::CustomFlexiblePool,
            flexibleDailyHourPool: [8.0, 8.0, 8.0, 8.0, 7.5],
        );
        $monday = new \DateTimeImmutable('2026-06-15', new \DateTimeZone('UTC'));
        $resolvedWeek = $this->employmentResolver->resolveWeeklyTargetForWeek($staff, $monday);

        $tracked = [];
        for ($day = 1; $day <= 4; ++$day) {
            $res = $this->resolver->resolve(
                staff: $staff,
                resolvedWeek: $resolvedWeek,
                activeDayOfWeek: $day,
                isoWeekLabel: 'KW 25',
                hasPlannedShiftToday: false,
                isFlextimeDay: false,
                catalog: $this->catalog,
                trackedNetMinutesByDay: $tracked,
                currentDayCreditedNetMinutes: 480,
                hasCurrentDayPunch: true,
            );
            self::assertSame(ClockTargetSource::ContractFallback, $res->targetSource);
            self::assertSame(480, $res->dailyTargetNetMinutes, sprintf('Day %d must pull 08:00 pool slot', $day));
            // Weekly target MUST match WeeklyBalanceCalculator (39.4h = 2364 min = 39:24, NOT 2370 min!)
            self::assertSame(2364, $res->weeklyProgress->weeklyTargetMinutes);
            self::assertSame('39:24', $res->weeklyProgress->weeklyTargetFormatted());
            $tracked[$day] = 480;
        }

        // Day 5: remaining pool slot is 7:30 (450 min)
        $day5 = $this->resolver->resolve(
            staff: $staff,
            resolvedWeek: $resolvedWeek,
            activeDayOfWeek: 5,
            isoWeekLabel: 'KW 25',
            hasPlannedShiftToday: false,
            isFlextimeDay: false,
            catalog: $this->catalog,
            trackedNetMinutesByDay: $tracked,
            currentDayCreditedNetMinutes: 450,
            hasCurrentDayPunch: true,
        );
        self::assertSame(ClockTargetSource::ContractFallback, $day5->targetSource);
        self::assertSame(450, $day5->dailyTargetNetMinutes);
        self::assertSame(2370, $day5->weeklyProgress->workedMinutesThisWeek);
        self::assertSame(2364, $day5->weeklyProgress->weeklyTargetMinutes);
        self::assertSame(6, $day5->weeklyProgress->weeklyBalanceMinutes);

        // Day 6: pool exhausted -> 00:00 (ExtraDayOvertime)
        $tracked[5] = 450;
        $day6 = $this->resolver->resolve(
            staff: $staff,
            resolvedWeek: $resolvedWeek,
            activeDayOfWeek: 6,
            isoWeekLabel: 'KW 25',
            hasPlannedShiftToday: false,
            isFlextimeDay: false,
            catalog: $this->catalog,
            trackedNetMinutesByDay: $tracked,
            currentDayCreditedNetMinutes: 180,
            hasCurrentDayPunch: true,
        );
        self::assertSame(ClockTargetSource::ExtraDayOvertime, $day6->targetSource);
        self::assertSame(0, $day6->dailyTargetNetMinutes);
    }

    public function testHolidayAbsenceInactiveSecondmentAndPlannedShiftPrecedence(): void
    {
        $staff = $this->createStaff(
            weeklyWorkDays: 5,
            weeklyHours: 40.0,
            mode: DailyDistributionMode::Even,
            entryDate: '2026-06-16', // Enters Tuesday
        );
        $monday = new \DateTimeImmutable('2026-06-15', new \DateTimeZone('UTC'));
        $resolvedWeek = $this->employmentResolver->resolveWeeklyTargetForWeek($staff, $monday);

        // 1. Pre-entry Monday -> FreeDay (00:00, Vor Eintritt)
        $preEntry = $this->resolver->resolve(
            staff: $staff,
            resolvedWeek: $resolvedWeek,
            activeDayOfWeek: 1,
            isoWeekLabel: 'KW 25',
            hasPlannedShiftToday: false,
            isFlextimeDay: false,
            catalog: $this->catalog,
        );
        self::assertSame(ClockTargetSource::FreeDay, $preEntry->targetSource);
        self::assertSame(0, $preEntry->dailyTargetNetMinutes);
        self::assertStringContainsString('Vor Eintritt', (string) $preEntry->targetSourceNote);

        // 2. Public holiday on Tuesday -> FreeDay (00:00) AND holiday credits full daily target to weekly progress!
        $holiday = $this->resolver->resolve(
            staff: $staff,
            resolvedWeek: $resolvedWeek,
            activeDayOfWeek: 2,
            isoWeekLabel: 'KW 25',
            hasPlannedShiftToday: false,
            isFlextimeDay: false,
            catalog: $this->catalog,
            facilityDayNotices: [2 => 'Feiertag'],
            currentDayCreditedNetMinutes: 120,
            hasCurrentDayPunch: true,
        );
        self::assertSame(ClockTargetSource::FreeDay, $holiday->targetSource);
        self::assertSame(0, $holiday->dailyTargetNetMinutes);
        self::assertSame(ContractualClockTargetResolver::NOTE_FACILITY_FREE_DAY, $holiday->targetSourceNote);
        // Holiday base credit (480) + 120 worked on holiday = 600 credited
        self::assertSame(600, $holiday->weeklyProgress->workedMinutesThisWeek);

        // 3. Full-day Urlaub on Wednesday -> FreeDay (00:00)
        $vacation = $this->resolver->resolve(
            staff: $staff,
            resolvedWeek: $resolvedWeek,
            activeDayOfWeek: 3,
            isoWeekLabel: 'KW 25',
            hasPlannedShiftToday: false,
            isFlextimeDay: false,
            catalog: $this->catalog,
            publishedDayEntries: [3 => new DayEntryRecord(dayOfWeek: 3, dayNote: 'Urlaub')],
        );
        self::assertSame(ClockTargetSource::FreeDay, $vacation->targetSource);
        self::assertSame(0, $vacation->dailyTargetNetMinutes);
        self::assertStringContainsString('Urlaub', (string) $vacation->targetSourceNote);

        // 4. Outgoing secondment on Thursday -> FreeDay (00:00, Abgeordnet)
        $seconded = $this->resolver->resolve(
            staff: $staff,
            resolvedWeek: $resolvedWeek,
            activeDayOfWeek: 4,
            isoWeekLabel: 'KW 25',
            hasPlannedShiftToday: false,
            isFlextimeDay: false,
            catalog: $this->catalog,
            isSecondedOutToday: true,
        );
        self::assertSame(ClockTargetSource::FreeDay, $seconded->targetSource);
        self::assertSame(0, $seconded->dailyTargetNetMinutes);
        self::assertSame(ContractualClockTargetResolver::NOTE_SECONDED_OUT, $seconded->targetSourceNote);

        // 5. Planned shift ALWAYS overrides contractual fallback (even on a 6th day!)
        $plannedOverride = $this->resolver->resolve(
            staff: $staff,
            resolvedWeek: $resolvedWeek,
            activeDayOfWeek: 6,
            isoWeekLabel: 'KW 25',
            hasPlannedShiftToday: true,
            isFlextimeDay: false,
            catalog: $this->catalog,
            trackedNetMinutesByDay: [2 => 480, 3 => 480, 4 => 480, 5 => 480],
            plannedShiftTargetNetMinutes: 300,
        );
        self::assertSame(ClockTargetSource::PlannedShift, $plannedOverride->targetSource);
        self::assertSame(300, $plannedOverride->dailyTargetNetMinutes);
    }

    public function testMidWeekContractPhaseChangeAndExactParityWithAnnualWorkspaceProjectionService(): void
    {
        $facilityId = FacilityId::fromString('019530c0-0000-7000-8000-000000000001');
        $staffId = StaffId::fromString('019530c0-0000-7000-8000-000000000101');
        $utc = new \DateTimeZone('UTC');

        // Scenario A: Even 5d/30h working Mon-Fri 6:00 + Sat 4:00 without ANY weekly schedule
        $staffEven = $this->createStaff(
            weeklyWorkDays: 5,
            weeklyHours: 30.0,
            mode: DailyDistributionMode::Even,
            staffId: $staffId,
        );
        $monday = new \DateTimeImmutable('2026-06-15', $utc);
        $isoWeek = IsoWeek::fromDate($monday);
        $weekKey = sprintf('%d-%02d', $isoWeek->year, $isoWeek->week);

        $trackedByDate = [
            '2026-06-15' => $this->createTrackedDay('2026-06-15', $staffId, 8, 0, 14, 0, 0, 360),
            '2026-06-16' => $this->createTrackedDay('2026-06-16', $staffId, 8, 0, 14, 0, 0, 360),
            '2026-06-17' => $this->createTrackedDay('2026-06-17', $staffId, 8, 0, 14, 0, 0, 360),
            '2026-06-18' => $this->createTrackedDay('2026-06-18', $staffId, 8, 0, 14, 0, 0, 360),
            '2026-06-19' => $this->createTrackedDay('2026-06-19', $staffId, 8, 0, 14, 0, 0, 360),
            '2026-06-20' => $this->createTrackedDay('2026-06-20', $staffId, 8, 0, 12, 0, 0, 240),
        ];

        $snapshotEven = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: 'Kita Ohne Dienstplan',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            staffMembers: [$staffEven],
            weeks: [],
        );

        $projectionEven = (new AnnualWorkspaceProjectionService(
            trackedWorkTimeProvider: $this->createTrackedProvider($staffId->toString(), $trackedByDate),
        ))->project(
            snapshot: $snapshotEven,
            useTrackedTime: true,
            timeTrackingEnabled: true,
            today: new \DateTimeImmutable('2026-06-21', $utc),
        )->findEmployee($staffId);

        self::assertNotNull($projectionEven);
        $weekResultEven = $projectionEven->weeklyResults[$weekKey];

        $resolvedEvenWeek = $this->employmentResolver->resolveWeeklyTargetForWeek($staffEven, $monday);
        $clockEvenSat = $this->resolver->resolve(
            staff: $staffEven,
            resolvedWeek: $resolvedEvenWeek,
            activeDayOfWeek: 6,
            isoWeekLabel: sprintf('KW %02d', $isoWeek->week),
            hasPlannedShiftToday: false,
            isFlextimeDay: false,
            catalog: $this->catalog,
            trackedNetMinutesByDay: [1 => 360, 2 => 360, 3 => 360, 4 => 360, 5 => 360],
            currentDayCreditedNetMinutes: 240,
            hasCurrentDayPunch: true,
        );

        // Exact minute parity between Clock WeeklyProgress and AnnualWorkspaceProjectionService!
        self::assertSame($weekResultEven->weeklyTarget->toInt(), $clockEvenSat->weeklyProgress->weeklyTargetMinutes);
        self::assertSame($weekResultEven->weeklyActual->toInt(), $clockEvenSat->weeklyProgress->workedMinutesThisWeek);
        self::assertSame($weekResultEven->weeklyDelta->toInt(), $clockEvenSat->weeklyProgress->weeklyBalanceMinutes);

        // Scenario B: Mid-week phase change (Mon-Tue 40h/5d -> Wed-Fri 30h/5d => weeklyTarget = 34:00 = 2040 min)
        $phaseStaff = new StaffMemberRecord(
            id: $staffId,
            displayName: 'Phase Change Kraft',
            personnelNumber: 'PC-01',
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
            contractPhases: [
                new ContractPhaseRecord('2026-01-01', '2026-06-16', 40.0, 5),
                new ContractPhaseRecord('2026-06-17', '2026-12-31', 30.0, 5),
            ],
        );

        $snapshotPhase = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: 'Kita Phase Change',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            staffMembers: [$phaseStaff],
            weeks: [],
        );
        $phaseTracked = [
            '2026-06-15' => $this->createTrackedDay('2026-06-15', $staffId, 8, 0, 16, 30, 30, 480),
            '2026-06-16' => $this->createTrackedDay('2026-06-16', $staffId, 8, 0, 16, 30, 30, 480),
            '2026-06-17' => $this->createTrackedDay('2026-06-17', $staffId, 8, 0, 14, 0, 0, 360),
            '2026-06-18' => $this->createTrackedDay('2026-06-18', $staffId, 8, 0, 14, 0, 0, 360),
            '2026-06-19' => $this->createTrackedDay('2026-06-19', $staffId, 8, 0, 14, 0, 0, 360),
        ];
        $projectionPhase = (new AnnualWorkspaceProjectionService(
            trackedWorkTimeProvider: $this->createTrackedProvider($staffId->toString(), $phaseTracked),
        ))->project(
            snapshot: $snapshotPhase,
            useTrackedTime: true,
            timeTrackingEnabled: true,
            today: new \DateTimeImmutable('2026-06-21', $utc),
        )->findEmployee($staffId);

        self::assertNotNull($projectionPhase);
        $weekResultPhase = $projectionPhase->weeklyResults[$weekKey];

        $resolvedPhaseWeek = $this->employmentResolver->resolveWeeklyTargetForWeek($phaseStaff, $monday);
        $clockPhaseFri = $this->resolver->resolve(
            staff: $phaseStaff,
            resolvedWeek: $resolvedPhaseWeek,
            activeDayOfWeek: 5,
            isoWeekLabel: sprintf('KW %02d', $isoWeek->week),
            hasPlannedShiftToday: false,
            isFlextimeDay: false,
            catalog: $this->catalog,
            trackedNetMinutesByDay: [1 => 480, 2 => 480, 3 => 360, 4 => 360],
            currentDayCreditedNetMinutes: 360,
            hasCurrentDayPunch: true,
        );

        self::assertSame(ClockTargetSource::ContractFallback, $clockPhaseFri->targetSource);
        self::assertSame(360, $clockPhaseFri->dailyTargetNetMinutes);
        self::assertSame($weekResultPhase->weeklyTarget->toInt(), $clockPhaseFri->weeklyProgress->weeklyTargetMinutes);
        self::assertSame($weekResultPhase->weeklyActual->toInt(), $clockPhaseFri->weeklyProgress->workedMinutesThisWeek);
        self::assertSame($weekResultPhase->weeklyDelta->toInt(), $clockPhaseFri->weeklyProgress->weeklyBalanceMinutes);
        self::assertSame(0, $clockPhaseFri->weeklyProgress->weeklyBalanceMinutes);
    }

    /**
     * @param array<int, float> $fixedWeekdayHours
     * @param list<float>       $flexibleDailyHourPool
     */
    private function createStaff(
        int $weeklyWorkDays,
        float $weeklyHours,
        DailyDistributionMode $mode,
        array $fixedWeekdayHours = [],
        array $flexibleDailyHourPool = [],
        ?string $entryDate = null,
        ?StaffId $staffId = null,
    ): StaffMemberRecord {
        return new StaffMemberRecord(
            id: $staffId ?? StaffId::fromString('019530c0-0000-7000-8000-000000000099'),
            displayName: 'Test Mitarbeiterin',
            personnelNumber: 'TM-001',
            areaId: null,
            isMinor: false,
            weeklyWorkDays: $weeklyWorkDays,
            weeklyHours: $weeklyHours,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 0.0,
            overtimeCarryoverMinutes: 0,
            azvDays: 0.0,
            regenerationDays: 0.0,
            sortOrder: 1,
            isActive: true,
            entryDate: $entryDate,
            defaultDistributionMode: $mode,
            defaultFixedWeekdayHours: $fixedWeekdayHours,
            defaultFlexibleDailyHourPool: $flexibleDailyHourPool,
        );
    }

    private function createTrackedDay(
        string $date,
        StaffId $staffId,
        int $startH,
        int $startM,
        int $endH,
        int $endM,
        int $breakMin,
        int $netMin,
    ): TrackedDaySummary {
        return new TrackedDaySummary(
            date: $date,
            staffId: $staffId,
            checkInHour: $startH,
            checkInMinute: $startM,
            checkOutHour: $endH,
            checkOutMinute: $endM,
            recordedBreakMinutes: $breakMin,
            effectiveBreakMinutes: $breakMin,
            netMinutes: $netMin,
            wasRetroactivelyEdited: false,
            confirmationStatus: 'confirmed',
        );
    }

    /**
     * @param array<string, TrackedDaySummary> $trackedByDate
     */
    private function createTrackedProvider(string $staffIdString, array $trackedByDate): TrackedWorkTimeProviderInterface
    {
        return new readonly class($staffIdString, $trackedByDate) implements TrackedWorkTimeProviderInterface {
            /**
             * @param array<string, TrackedDaySummary> $trackedByDate
             */
            public function __construct(
                private string $staffIdString,
                private array $trackedByDate,
            ) {
            }

            public function findConfirmedOrActiveInDateRange(
                FacilityId $facilityId,
                \DateTimeImmutable $fromDate,
                \DateTimeImmutable $toDate,
            ): array {
                return [$this->staffIdString => $this->trackedByDate];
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
}
