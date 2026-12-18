<?php

declare(strict_types=1);

namespace App\Tests\Unit\ShiftPlanning\Domain;

use App\SharedKernel\Domain\Minutes;
use App\SharedKernel\Domain\ScheduleCodeCatalog;
use App\SharedKernel\Domain\ScheduleCodeCounter;
use App\SharedKernel\Domain\ScheduleCodeDefinition;
use App\SharedKernel\Domain\ScheduleCodeEffect;
use App\SharedKernel\Domain\ScheduleCodeOrigin;
use App\SharedKernel\Domain\TimeRange;
use App\ShiftPlanning\Domain\AnnualCounters;
use App\ShiftPlanning\Domain\BreakCalculationMode;
use App\ShiftPlanning\Domain\DailyShiftEntry;
use App\ShiftPlanning\Domain\RollingAccounts;
use App\ShiftPlanning\Domain\WeeklyBalanceCalculator;
use App\ShiftPlanning\Domain\WeeklyCalculationInput;
use PHPUnit\Framework\TestCase;

final class WeeklyBalanceCalculatorTest extends TestCase
{
    private WeeklyBalanceCalculator $calculator;

    protected function setUp(): void
    {
        $this->calculator = new WeeklyBalanceCalculator();
    }

    public function testEmptyWeekSetsWeeklyTargetToZeroAndPreservesCarryovers(): void
    {
        $input = new WeeklyCalculationInput(
            baseWorkdays: 5,
            contractWeeklyHours: 39.4,
            days: [
                new DailyShiftEntry(),
                new DailyShiftEntry(),
                new DailyShiftEntry(),
                new DailyShiftEntry(),
                new DailyShiftEntry(),
            ],
            previousOvertimeBalance: Minutes::fromHoursAndMinutes(4, 15),
            previousAccounts: new RollingAccounts(vacationDays: 28.0, azvDays: 2.0, regenerationDays: 2.0),
            previousCounters: new AnnualCounters(bildungsurlaub: 1, krank: 2, kindkrank: 3, krankMitAttest: 4, karenztag: 5),
        );

        $result = $this->calculator->calculate($input);

        self::assertTrue($result->isEmptyWeek);
        self::assertSame(5, $result->effectiveWorkdays);
        self::assertSame(0, $result->weeklyTarget->value);
        self::assertSame(0, $result->weeklyActual->value);
        self::assertSame(0, $result->weeklyDelta->value);
        self::assertSame(255, $result->newOvertimeBalance->value);
        self::assertSame(28.0, $result->accounts->vacationDays);
        self::assertSame(2.0, $result->accounts->azvDays);
        self::assertSame(2.0, $result->accounts->regenerationDays);
        self::assertSame(3, $result->annualCounters->kindkrank);
    }

    public function testSchuleAndFreiReduceEffectiveWorkdaysWhileUeberstundenAndMehrzeitReduceOvertimeBalance(): void
    {
        // Case 1: Schule reduces effective workdays from 5 to 4 -> DailyTarget = 40h / 4 = 10h
        // Worked 3 days * 10h net (08:00-18:45 = 10:45 - 0:45 = 10:00) + 1 day Urlaub (10h) + 1 day Schule (0h) = 40h
        $schuleInput = new WeeklyCalculationInput(
            baseWorkdays: 5,
            contractWeeklyHours: 40.0,
            days: [
                new DailyShiftEntry(firstBlock: TimeRange::fromStrings('08:00', '18:45')),
                new DailyShiftEntry(firstBlock: TimeRange::fromStrings('08:00', '18:45')),
                new DailyShiftEntry(firstBlock: TimeRange::fromStrings('08:00', '18:45')),
                new DailyShiftEntry(note: 'Urlaub'),
                new DailyShiftEntry(note: 'Schule'),
            ],
        );

        $schuleResult = $this->calculator->calculate($schuleInput);

        self::assertFalse($schuleResult->isEmptyWeek);
        self::assertSame(4, $schuleResult->effectiveWorkdays);
        self::assertSame(600, $schuleResult->dailyTargets[3]->value);
        self::assertSame(2400, $schuleResult->weeklyTarget->value);
        self::assertSame(2400, $schuleResult->weeklyActual->value);
        self::assertSame(0, $schuleResult->weeklyDelta->value);

        // Case 2: Ueberstunden & Mehrzeit do NOT reduce effective workdays -> overtime balance drops
        $overtimeReductionInput = new WeeklyCalculationInput(
            baseWorkdays: 5,
            contractWeeklyHours: 40.0,
            days: [
                new DailyShiftEntry(firstBlock: TimeRange::fromStrings('08:00', '16:30')), // 8h net
                new DailyShiftEntry(firstBlock: TimeRange::fromStrings('08:00', '16:30')), // 8h net
                new DailyShiftEntry(firstBlock: TimeRange::fromStrings('08:00', '16:30')), // 8h net
                new DailyShiftEntry(note: 'Ueberstunden'), // 0h
                new DailyShiftEntry(note: 'Mehrzeit'),     // 0h
            ],
            previousOvertimeBalance: Minutes::fromHours(20),
        );

        $overtimeResult = $this->calculator->calculate($overtimeReductionInput);

        self::assertSame(5, $overtimeResult->effectiveWorkdays);
        self::assertSame(480, $overtimeResult->dailyTargets[0]->value);
        self::assertSame(2400, $overtimeResult->weeklyTarget->value);
        self::assertSame(1440, $overtimeResult->weeklyActual->value);
        self::assertSame(-960, $overtimeResult->weeklyDelta->value);
        self::assertSame(240, $overtimeResult->newOvertimeBalance->value); // 20h - 16h = 4h
    }

    public function testPartialVacationAndSpecialRulePartialWorkOnFullAbsenceDays(): void
    {
        // DailyTarget = 40h / 5 = 8h (480 min)
        // Mon: U 0,5 + 4h work (08:00-12:00) -> net 8h, vacation deduction = 0.50
        // Tue: Urlaub + 4h work (08:00-12:00) -> Sonderregel AJ9: deduction = (480 - 240) / 480 = 0.50
        // Wed: AZV + 2h work (08:00-10:00) -> Sonderregel AK9: deduction = (480 - 120) / 480 = 0.75
        // Thu: RT + 6h work (08:00-14:00) -> Sonderregel AL9: deduction = (480 - 360) / 480 = 0.25
        // Fri: Urlaub (no work) -> full deduction = 1.00
        $input = new WeeklyCalculationInput(
            baseWorkdays: 5,
            contractWeeklyHours: 40.0,
            days: [
                new DailyShiftEntry(firstBlock: TimeRange::fromStrings('08:00', '12:00'), note: 'U 0,5'),
                new DailyShiftEntry(firstBlock: TimeRange::fromStrings('08:00', '12:00'), note: 'Urlaub'),
                new DailyShiftEntry(firstBlock: TimeRange::fromStrings('08:00', '10:00'), note: 'AZV'),
                new DailyShiftEntry(firstBlock: TimeRange::fromStrings('08:00', '14:00'), note: 'RT'),
                new DailyShiftEntry(note: 'Urlaub'),
            ],
            previousAccounts: new RollingAccounts(vacationDays: 30.0, azvDays: 3.0, regenerationDays: 2.0),
        );

        $result = $this->calculator->calculate($input);

        self::assertSame(2400, $result->weeklyTarget->value);
        self::assertSame(2400, $result->weeklyActual->value);
        self::assertSame(0, $result->weeklyDelta->value);

        // Vacation: 30.0 - (0.5 + 0.5 + 1.0) = 28.0
        self::assertSame(28.0, $result->accounts->vacationDays);
        // AZV: 3.0 - 0.75 = 2.25
        self::assertSame(2.25, $result->accounts->azvDays);
        // RT: 2.0 - 0.25 = 1.75
        self::assertSame(1.75, $result->accounts->regenerationDays);
    }

    public function testRollingAccountRoundingAndAnnualCountersIncludingKrankKind(): void
    {
        // Contract 39.4h / 5 = 473 min daily target
        // Mon: BU, Tue: K, Wed: Krank Kind, Thu: KA, Fri: Krank ohne Attest
        $input = new WeeklyCalculationInput(
            baseWorkdays: 5,
            contractWeeklyHours: 39.4,
            days: [
                new DailyShiftEntry(note: 'BU'),
                new DailyShiftEntry(note: 'K'),
                new DailyShiftEntry(note: 'Krank Kind'),
                new DailyShiftEntry(note: 'KA'),
                new DailyShiftEntry(note: 'Krank ohne Attest'),
            ],
            previousCounters: new AnnualCounters(
                bildungsurlaub: 2,
                krank: 1,
                kindkrank: 4,
                krankMitAttest: 3,
                karenztag: 0,
            ),
        );

        $result = $this->calculator->calculate($input);

        self::assertSame(1, $result->weeklyCounters->bildungsurlaub);
        self::assertSame(1, $result->weeklyCounters->krank);
        self::assertSame(1, $result->weeklyCounters->kindkrank);
        self::assertSame(1, $result->weeklyCounters->krankMitAttest);
        self::assertSame(1, $result->weeklyCounters->karenztag);

        self::assertSame(3, $result->annualCounters->bildungsurlaub);
        self::assertSame(2, $result->annualCounters->krank);
        self::assertSame(5, $result->annualCounters->kindkrank);
        self::assertSame(4, $result->annualCounters->krankMitAttest);
        self::assertSame(1, $result->annualCounters->karenztag);
    }

    public function testPerDayWeeklyTargetHoursOverrideAveragesMondayToFriday(): void
    {
        // Mon-Tue: 40h, Wed-Fri: 30h -> average weekly target = (40+40+30+30+30)/5 = 34.0h = 2040 min
        $input = new WeeklyCalculationInput(
            baseWorkdays: 5,
            contractWeeklyHours: 40.0,
            days: [
                new DailyShiftEntry(note: 'Urlaub', overrideWeeklyTargetHours: 40.0), // 8h = 480
                new DailyShiftEntry(note: 'Urlaub', overrideWeeklyTargetHours: 40.0), // 8h = 480
                new DailyShiftEntry(note: 'Urlaub', overrideWeeklyTargetHours: 30.0), // 6h = 360
                new DailyShiftEntry(note: 'Urlaub', overrideWeeklyTargetHours: 30.0), // 6h = 360
                new DailyShiftEntry(note: 'Urlaub', overrideWeeklyTargetHours: 30.0), // 6h = 360
            ],
            breakMode: BreakCalculationMode::FullDeduction,
            previousAccounts: new RollingAccounts(vacationDays: 10.0),
        );

        $result = $this->calculator->calculate($input);

        self::assertSame(480, $result->dailyTargets[0]->value);
        self::assertSame(360, $result->dailyTargets[2]->value);
        self::assertSame(2040, $result->weeklyTarget->value);
        self::assertSame(2040, $result->weeklyActual->value);
        self::assertSame(0, $result->weeklyDelta->value);
        self::assertSame(5.0, $result->accounts->vacationDays);
    }

    public function testAllFiveDaysFreiDoesNotDivideByZero(): void
    {
        $input = new WeeklyCalculationInput(
            baseWorkdays: 5,
            contractWeeklyHours: 40.0,
            days: [
                new DailyShiftEntry(note: 'Frei'),
                new DailyShiftEntry(note: 'Frei'),
                new DailyShiftEntry(note: 'Frei'),
                new DailyShiftEntry(note: 'Frei'),
                new DailyShiftEntry(note: 'Frei'),
            ],
        );

        $result = $this->calculator->calculate($input);

        self::assertSame(0, $result->effectiveWorkdays);
        self::assertSame(0, $result->dailyTargets[0]->value);
        self::assertSame(0, $result->weeklyActual->value);
    }

    public function testCompositePipeSeparatedNotesDeductAccountsIncrementCountersAndReduceWorkdays(): void
    {
        // Mon: "W1 | Urlaub" -> FullPaid, deducts 1.0 leave day
        // Tue: "Springer Mitte | Krank" -> FullPaid, increments K counter by 1
        // Wed: "W1 | Urlaub 0,5" + 5h work -> PartialHalf, deducts 0.5 leave day
        // Thu: "W1 | Schule" -> reduces effective workdays from 5 to 4 (dailyTarget = 40h / 4 = 10h = 600m)
        // Fri: "ohnePause | Dienstberatung" + 10h work (08:00-18:00) -> 0m break, 600m net
        $input = new WeeklyCalculationInput(
            baseWorkdays: 5,
            contractWeeklyHours: 40.0,
            days: [
                new DailyShiftEntry(note: 'W1 | Urlaub'),
                new DailyShiftEntry(note: 'Springer Mitte | Krank'),
                new DailyShiftEntry(firstBlock: TimeRange::fromStrings('08:00', '13:00'), note: 'W1 | Urlaub 0,5'),
                new DailyShiftEntry(note: 'W1 | Schule'),
                new DailyShiftEntry(firstBlock: TimeRange::fromStrings('08:00', '18:00'), note: 'ohnePause | Dienstberatung'),
            ],
            previousAccounts: new RollingAccounts(vacationDays: 30.0, azvDays: 2.0, regenerationDays: 2.0),
        );

        $result = $this->calculator->calculate($input);

        self::assertSame(4, $result->effectiveWorkdays);
        self::assertSame(600, $result->dailyTargets[0]->value);
        self::assertSame(2400, $result->weeklyTarget->value);
        self::assertSame(2400, $result->weeklyActual->value);
        self::assertSame(0, $result->weeklyDelta->value);
        self::assertSame(28.5, $result->accounts->vacationDays);
        self::assertSame(1, $result->weeklyCounters->krank);
        self::assertSame(1, $result->annualCounters->krank);
        self::assertSame(0, $result->dailyResults[4]->breakTime->value);
    }

    public function testSaturdayKitaSommerfestAddsToActualAndOvertimeWithoutInflatingWeeklyTarget(): void
    {
        // Full-time 40h/5d employee works Mo-Fr 8h net (08:00-16:30 = 8:30 gross - 30m break = 8:00 net)
        // + Saturday Kita Sommerfest 09:00-14:00 (5:00 gross, <= 6h -> 0m break = 5:00 net).
        // Weekly Soll MUST remain 40:00h (2400 min), Ist = 45:00h (2700 min), Ueberstunden = +5:00h (+300 min).
        $input = new WeeklyCalculationInput(
            baseWorkdays: 5,
            contractWeeklyHours: 40.0,
            days: [
                new DailyShiftEntry(firstBlock: TimeRange::fromStrings('08:00', '16:30')),
                new DailyShiftEntry(firstBlock: TimeRange::fromStrings('08:00', '16:30')),
                new DailyShiftEntry(firstBlock: TimeRange::fromStrings('08:00', '16:30')),
                new DailyShiftEntry(firstBlock: TimeRange::fromStrings('08:00', '16:30')),
                new DailyShiftEntry(firstBlock: TimeRange::fromStrings('08:00', '16:30')),
                new DailyShiftEntry(firstBlock: TimeRange::fromStrings('09:00', '14:00'), note: 'Kita Sommerfest'),
                new DailyShiftEntry(),
            ],
        );

        $result = $this->calculator->calculate($input);

        self::assertFalse($result->isEmptyWeek);
        self::assertSame(5, $result->effectiveWorkdays);
        self::assertSame(0, $result->dailyTargets[5]->value);
        self::assertSame(0, $result->dailyTargets[6]->value);
        self::assertSame(0, $result->dailyResults[5]->breakTime->value);
        self::assertSame(300, $result->dailyResults[5]->netTime->value);
        self::assertSame(2400, $result->weeklyTarget->value);
        self::assertSame(2700, $result->weeklyActual->value);
        self::assertSame(300, $result->weeklyDelta->value);
        self::assertSame(300, $result->newOvertimeBalance->value);
    }

    public function testSaturdayShiftOverSixHoursDeductsStatutoryArbZgBreak(): void
    {
        // Saturday 08:00-15:00 (7:00 raw) -> 30m statutory ArbZG break -> 6:30 net (390 min)
        $input = new WeeklyCalculationInput(
            baseWorkdays: 5,
            contractWeeklyHours: 40.0,
            days: [
                new DailyShiftEntry(firstBlock: TimeRange::fromStrings('08:00', '16:30')),
                new DailyShiftEntry(firstBlock: TimeRange::fromStrings('08:00', '16:30')),
                new DailyShiftEntry(firstBlock: TimeRange::fromStrings('08:00', '16:30')),
                new DailyShiftEntry(firstBlock: TimeRange::fromStrings('08:00', '16:30')),
                new DailyShiftEntry(firstBlock: TimeRange::fromStrings('08:00', '16:30')),
                new DailyShiftEntry(firstBlock: TimeRange::fromStrings('08:00', '15:00'), note: 'Tag der offenen Tuer'),
                new DailyShiftEntry(),
            ],
        );

        $result = $this->calculator->calculate($input);

        self::assertSame(30, $result->dailyResults[5]->automaticBreakTime->value);
        self::assertSame(30, $result->dailyResults[5]->breakTime->value);
        self::assertSame(390, $result->dailyResults[5]->netTime->value);
        self::assertSame(2400, $result->weeklyTarget->value);
        self::assertSame(2790, $result->weeklyActual->value);
        self::assertSame(390, $result->weeklyDelta->value);
    }

    public function testOvertimeCreditAddsNetOvertimeWithoutInflatingWeeklyTargetOrBreaks(): void
    {
        // Employee works exact 40h Soll and 40h Ist (5 x 08:00-16:30 with 30m break = 8h net each)
        // + 90 min (+01:30 h) manual overtime credit from facility management.
        // Soll MUST remain 40:00h (2400 min), Ist MUST remain 40:00h (2400 min),
        // weeklyDelta and newOvertimeBalance MUST become +01:30h (+90 min).
        $input = new WeeklyCalculationInput(
            baseWorkdays: 5,
            contractWeeklyHours: 40.0,
            days: [
                new DailyShiftEntry(firstBlock: TimeRange::fromStrings('08:00', '16:30')),
                new DailyShiftEntry(firstBlock: TimeRange::fromStrings('08:00', '16:30')),
                new DailyShiftEntry(firstBlock: TimeRange::fromStrings('08:00', '16:30')),
                new DailyShiftEntry(firstBlock: TimeRange::fromStrings('08:00', '16:30')),
                new DailyShiftEntry(firstBlock: TimeRange::fromStrings('08:00', '16:30')),
            ],
            overtimeCreditMinutes: 90,
        );

        $result = $this->calculator->calculate($input);

        self::assertSame(2400, $result->weeklyTarget->value);
        self::assertSame(2400, $result->weeklyActual->value);
        self::assertSame(90, $result->overtimeCredit->value);
        self::assertSame(90, $result->weeklyDelta->value);
        self::assertSame(90, $result->newOvertimeBalance->value);
        self::assertSame('+01:30', $result->newOvertimeBalance->formatSigned());
    }

    public function testRevokedZeroOvertimeCreditContributesZeroMinutes(): void
    {
        $input = new WeeklyCalculationInput(
            baseWorkdays: 5,
            contractWeeklyHours: 40.0,
            days: [
                new DailyShiftEntry(firstBlock: TimeRange::fromStrings('08:00', '16:30')),
                new DailyShiftEntry(firstBlock: TimeRange::fromStrings('08:00', '16:30')),
                new DailyShiftEntry(firstBlock: TimeRange::fromStrings('08:00', '16:30')),
                new DailyShiftEntry(firstBlock: TimeRange::fromStrings('08:00', '16:30')),
                new DailyShiftEntry(firstBlock: TimeRange::fromStrings('08:00', '16:30')),
            ],
            overtimeCreditMinutes: 0,
        );

        $result = $this->calculator->calculate($input);

        self::assertSame(2400, $result->weeklyTarget->value);
        self::assertSame(2400, $result->weeklyActual->value);
        self::assertSame(0, $result->overtimeCredit->value);
        self::assertSame(0, $result->weeklyDelta->value);
        self::assertSame(0, $result->newOvertimeBalance->value);
    }

    public function testCustomScheduleCodesDeductAccountsIncrementSensitiveCountersAndPreserveBalance(): void
    {
        $customCatalog = ScheduleCodeCatalog::merge(
            carrierCodes: [
                new ScheduleCodeDefinition(
                    id: '019b1000-0000-7000-8000-000000000401',
                    code: 'FOBI',
                    fullName: 'Fortbildung extern',
                    effect: ScheduleCodeEffect::PaidNeutralDay,
                    counter: ScheduleCodeCounter::None,
                    absenceFraction: 1.0,
                    origin: ScheduleCodeOrigin::Carrier,
                ),
            ],
            facilityCodes: [
                new ScheduleCodeDefinition(
                    id: '019b1000-0000-7000-8000-000000000402',
                    code: 'ORGA',
                    fullName: 'Teamtag-Orga',
                    effect: ScheduleCodeEffect::HintOnly,
                    origin: ScheduleCodeOrigin::Facility,
                ),
                new ScheduleCodeDefinition(
                    id: '019b1000-0000-7000-8000-000000000403',
                    code: 'AU0,5',
                    fullName: 'Halber Sonderurlaub',
                    effect: ScheduleCodeEffect::PartialPaidAbsence,
                    counter: ScheduleCodeCounter::Urlaub,
                    counterDelta: 0.5,
                    absenceFraction: 0.5,
                    origin: ScheduleCodeOrigin::Facility,
                ),
                new ScheduleCodeDefinition(
                    id: '019b1000-0000-7000-8000-000000000404',
                    code: 'K-CUSTOM',
                    fullName: 'Krankheit Sonderfall',
                    effect: ScheduleCodeEffect::PaidNeutralDay,
                    counter: ScheduleCodeCounter::Krank,
                    counterDelta: 1.0,
                    absenceFraction: 1.0,
                    isSensitive: true,
                    origin: ScheduleCodeOrigin::Facility,
                ),
            ],
        );

        $customCalculator = new WeeklyBalanceCalculator(customCatalog: $customCatalog);

        // Daily target = 40h / 5 = 8h (480 min)
        // Mon: ORGA + 08:00-16:30 (8h net, 0 counter effect) -> 480
        // Tue: FOBI (no work -> 8h net, +/- 0) -> 480
        // Wed: AU0,5 + 08:00-12:00 (4h + 4h = 8h net, -0.5 Urlaub) -> 480
        // Thu: AU0,5 (no work -> 4h net, -4h delta, -0.5 Urlaub) -> 240
        // Fri: K-CUSTOM (8h net, +/- 0, +1 K counter) -> 480
        // Total actual = 2160 min, target = 2400 min -> delta = -240 min (-4h = -0.5 day)
        $result = $customCalculator->calculate(new WeeklyCalculationInput(
            baseWorkdays: 5,
            contractWeeklyHours: 40.0,
            days: [
                new DailyShiftEntry(firstBlock: TimeRange::fromStrings('08:00', '16:30'), note: 'ORGA'),
                new DailyShiftEntry(note: 'FOBI'),
                new DailyShiftEntry(firstBlock: TimeRange::fromStrings('08:00', '12:00'), note: 'AU0,5'),
                new DailyShiftEntry(note: 'AU0,5'),
                new DailyShiftEntry(note: 'K-CUSTOM'),
            ],
            previousAccounts: new RollingAccounts(vacationDays: 20.0, azvDays: 2.0, regenerationDays: 2.0),
        ));

        self::assertSame(2400, $result->weeklyTarget->value);
        self::assertSame(2160, $result->weeklyActual->value);
        self::assertSame(-240, $result->weeklyDelta->value);
        self::assertSame(19.0, $result->accounts->vacationDays);
        self::assertSame(2.0, $result->accounts->azvDays);
        self::assertSame(1, $result->weeklyCounters->krank);
        self::assertSame(1, $result->annualCounters->krank);
    }
}
