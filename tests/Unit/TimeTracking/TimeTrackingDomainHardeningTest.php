<?php

declare(strict_types=1);

namespace App\Tests\Unit\TimeTracking;

use App\Contracts\TimeTracking\PlannedShiftForDay;
use App\SharedKernel\Domain\WorkLocation;
use App\ShiftPlanning\Domain\BreakCalculationMode;
use App\TimeTracking\Domain\BillingTimeChoice;
use App\TimeTracking\Domain\BillingTimeChoiceEvaluator;
use App\TimeTracking\Domain\OvernightShiftPolicy;
use App\TimeTracking\Domain\OvertimeCreditReasonPresets;
use App\TimeTracking\Domain\OvertimeCreditValidationException;
use App\TimeTracking\Domain\PunchSessionStatus;
use App\TimeTracking\Domain\RestPeriodEvaluator;
use App\TimeTracking\Domain\RetroactiveEditInput;
use App\TimeTracking\Domain\RetroactiveEditValidationException;
use App\TimeTracking\Domain\RetroactiveEditValidator;
use App\TimeTracking\Domain\SameDayBillingAdjustmentPolicy;
use App\TimeTracking\Domain\SameDayBillingAdjustmentValidationException;
use App\TimeTracking\Domain\TimeEntryConfirmationStatus;
use App\TimeTracking\Domain\TimeInterval;
use App\TimeTracking\Domain\TrackedWorkTimeCalculator;
use PHPUnit\Framework\TestCase;

final class TimeTrackingDomainHardeningTest extends TestCase
{
    public function testRestPeriodEvaluatorChecksAdultAndMinorBoundariesAndFallbacks(): void
    {
        $evaluator = new RestPeriodEvaluator();
        $tz = new \DateTimeZone('Europe/Berlin');

        self::assertSame(660, $evaluator->requiredRestMinutes(false));
        self::assertSame(720, $evaluator->requiredRestMinutes(true));

        $seg1 = new TimeInterval(new \DateTimeImmutable('2026-06-10 08:00', $tz), new \DateTimeImmutable('2026-06-10 16:00', $tz));
        $seg2 = new TimeInterval(new \DateTimeImmutable('2026-06-10 17:00', $tz), new \DateTimeImmutable('2026-06-10 20:00', $tz));
        $openSeg = new TimeInterval(new \DateTimeImmutable('2026-06-10 21:00', $tz), null);

        self::assertSame('20:00', $evaluator->latestClosedEndAt([$seg2, $seg1, $openSeg], [])?->format('H:i'));
        self::assertSame('16:00', $evaluator->latestClosedEndAt([$openSeg], [$seg1])?->format('H:i'));
        self::assertNull($evaluator->latestClosedEndAt([], []));

        self::assertSame('08:00', $evaluator->earliestStartAt([$seg2, $seg1], [])?->format('H:i'));
        self::assertSame('08:00', $evaluator->earliestStartAt([], [$seg1])?->format('H:i'));
        self::assertNull($evaluator->earliestStartAt([], []));

        $prevEnd = new \DateTimeImmutable('2026-06-10 20:00', $tz);
        self::assertNull($evaluator->evaluate(null, $prevEnd, false));
        self::assertNull($evaluator->evaluate($prevEnd, new \DateTimeImmutable('2026-06-10 19:00', $tz), false));

        // Adult exact boundary: 10:59 violation vs 11:00 ok
        $adultViolation = $evaluator->evaluate($prevEnd, new \DateTimeImmutable('2026-06-11 06:59', $tz), false, RestPeriodEvaluator::CONTEXT_CHECK_IN);
        self::assertNotNull($adultViolation);
        self::assertSame(659, $adultViolation->observedRestMinutes);
        self::assertStringContainsString('ArbZG', $adultViolation->message);
        self::assertNull($evaluator->evaluate($prevEnd, new \DateTimeImmutable('2026-06-11 07:00', $tz), false));

        // Minor exact boundary: 11:59 violation (planned shift context) vs 12:00 ok
        $minorViolation = $evaluator->evaluate($prevEnd, new \DateTimeImmutable('2026-06-11 07:59', $tz), true, RestPeriodEvaluator::CONTEXT_PLANNED_SHIFT);
        self::assertNotNull($minorViolation);
        self::assertSame(719, $minorViolation->observedRestMinutes);
        self::assertStringContainsString('JArbSchG', $minorViolation->message);
        self::assertStringContainsString('Ruhezeit vor naechstem Dienst', $minorViolation->message);
        self::assertNull($evaluator->evaluate($prevEnd, new \DateTimeImmutable('2026-06-11 08:00', $tz), true));
    }

    public function testRetroactiveEditValidatorEnforcesAllRulesAndAllowsValidOvernightEdit(): void
    {
        $validator = new RetroactiveEditValidator();
        $tz = new \DateTimeZone('Europe/Berlin');
        $seg = new TimeInterval(new \DateTimeImmutable('2026-06-10 08:00', $tz), new \DateTimeImmutable('2026-06-10 16:00', $tz));
        $brk = new TimeInterval(new \DateTimeImmutable('2026-06-10 12:00', $tz), new \DateTimeImmutable('2026-06-10 12:30', $tz));

        // Valid overnight edit
        $overnight = new TimeInterval(new \DateTimeImmutable('2026-06-10 22:00', $tz), new \DateTimeImmutable('2026-06-11 06:00', $tz));
        $validator->validate(new RetroactiveEditInput('2026-06-10', [$overnight], [], 30, 'Nachtschicht korrigiert'));
        self::addToAssertionCount(1);

        $invalidInputs = [
            new RetroactiveEditInput('2026-06-10', [$seg], [], 30, 'kurz'),
            new RetroactiveEditInput('10.06.2026', [$seg], [], 30, 'Gueltige Begruendung'),
            new RetroactiveEditInput('2026-06-10', [], [], 0, 'Gueltige Begruendung'),
            new RetroactiveEditInput('2026-06-10', [new TimeInterval(new \DateTimeImmutable('2026-06-10 08:00', $tz), null)], [], 0, 'Gueltige Begruendung'),
            new RetroactiveEditInput('2026-06-10', [new TimeInterval(new \DateTimeImmutable('2026-06-11 08:00', $tz), new \DateTimeImmutable('2026-06-11 12:00', $tz))], [], 0, 'Gueltige Begruendung'),
            new RetroactiveEditInput('2026-06-10', [new TimeInterval(new \DateTimeImmutable('2026-06-10 22:00', $tz), new \DateTimeImmutable('2026-06-12 01:00', $tz))], [], 0, 'Gueltige Begruendung'),
            new RetroactiveEditInput('2026-06-10', [$seg, new TimeInterval(new \DateTimeImmutable('2026-06-10 15:30', $tz), new \DateTimeImmutable('2026-06-10 17:00', $tz))], [], 0, 'Gueltige Begruendung'),
            new RetroactiveEditInput('2026-06-10', [$seg], [], -5, 'Gueltige Begruendung'),
            new RetroactiveEditInput('2026-06-10', [$seg], [], 481, 'Gueltige Begruendung'),
            new RetroactiveEditInput('2026-06-10', [$seg], [new TimeInterval(new \DateTimeImmutable('2026-06-10 12:00', $tz), null)], 30, 'Gueltige Begruendung'),
            new RetroactiveEditInput('2026-06-10', [$seg], [$brk, new TimeInterval(new \DateTimeImmutable('2026-06-10 12:15', $tz), new \DateTimeImmutable('2026-06-10 12:45', $tz))], 45, 'Gueltige Begruendung'),
            new RetroactiveEditInput('2026-06-10', [$seg], [new TimeInterval(new \DateTimeImmutable('2026-06-10 16:00', $tz), new \DateTimeImmutable('2026-06-10 16:30', $tz))], 30, 'Gueltige Begruendung'),
        ];

        foreach ($invalidInputs as $input) {
            try {
                $validator->validate($input);
                self::fail('Expected RetroactiveEditValidationException.');
            } catch (RetroactiveEditValidationException) {
                self::addToAssertionCount(1);
            }
        }

        // Unchanged no-op rejected
        $this->expectException(RetroactiveEditValidationException::class);
        $validator->validate(new RetroactiveEditInput('2026-06-10', [$seg], [$brk], 30, 'Keine Aenderung'), [$seg], [$brk], 30);
    }

    public function testOvernightShiftPolicyAndOvertimeCreditReasonPresets(): void
    {
        $policy = new OvernightShiftPolicy();
        $tz = new \DateTimeZone('Europe/Berlin');
        $workDate = new \DateTimeImmutable('2026-06-10', $tz);
        $start = new \DateTimeImmutable('2026-06-10 22:00:00', $tz);

        self::assertTrue($policy->isActiveOvernightShift(PunchSessionStatus::Working, $workDate, $start, $start->modify('+57600 seconds')));
        self::assertFalse($policy->isActiveOvernightShift(PunchSessionStatus::Working, $workDate, $start, $start->modify('+57601 seconds')));
        self::assertFalse($policy->isActiveOvernightShift(PunchSessionStatus::CheckedOut, $workDate, $start, $start->modify('+3600 seconds')));
        self::assertFalse($policy->isActiveOvernightShift(PunchSessionStatus::Working, $workDate, null, $start->modify('+3600 seconds')));
        self::assertFalse($policy->isActiveOvernightShift(PunchSessionStatus::Working, new \DateTimeImmutable('2026-06-09', $tz), $start, new \DateTimeImmutable('2026-06-11 02:00:00', $tz)));

        $segLate = new TimeInterval(new \DateTimeImmutable('2026-06-10 23:00', $tz), null);
        $segLateClosed = new TimeInterval(new \DateTimeImmutable('2026-06-10 23:00', $tz), new \DateTimeImmutable('2026-06-10 23:30', $tz));
        $segEarly = new TimeInterval($start, new \DateTimeImmutable('2026-06-10 22:30', $tz));
        self::assertSame('23:00', $policy->resolveShiftStartAt([$segLate, $segEarly], [])?->format('H:i'));
        self::assertSame('22:00', $policy->resolveShiftStartAt([$segLateClosed, $segEarly], [])?->format('H:i'));
        self::assertSame('22:00', $policy->resolveShiftStartAt([], [$segEarly])?->format('H:i'));
        self::assertNull($policy->resolveShiftStartAt([], []));
        self::assertTrue($policy->isActiveOvernightFromIntervals(PunchSessionStatus::OnBreak, $workDate, [$segEarly], [], $start->modify('+3 hours')));
        self::assertSame('Nachtschicht vom 10.06.2026 (laeuft seit 22:00)', $policy->formatActiveOvernightBadge($workDate, $start));

        // OvertimeCreditReasonPresets
        $p1 = OvertimeCreditReasonPresets::resolvePresetAndReason('Elternabend / Veranstaltung', null);
        self::assertSame('Elternabend / Veranstaltung', $p1['reason']);

        $p2 = OvertimeCreditReasonPresets::resolvePresetAndReason('Elternabend / Veranstaltung', 'Gruppe Sterne');
        self::assertSame('Elternabend / Veranstaltung: Gruppe Sterne', $p2['reason']);

        $p3 = OvertimeCreditReasonPresets::resolvePresetAndReason('Elternabend / Veranstaltung', 'Elternabend / Veranstaltung: schon enthalten');
        self::assertSame('Elternabend / Veranstaltung: schon enthalten', $p3['reason']);

        $p4 = OvertimeCreditReasonPresets::resolvePresetAndReason(null, 'Gute Begruendung');
        self::assertSame(OvertimeCreditReasonPresets::PRESET_OTHER, $p4['preset']);
        self::assertSame('Gute Begruendung', $p4['reason']);

        $p5 = OvertimeCreditReasonPresets::resolvePresetAndReason('Sonstiges', 'Eigener Grund');
        self::assertSame('Eigener Grund', $p5['reason']);

        $invalidPresets = [
            ['', ''],
            ['', 'Sonstiges'],
            ['', 'ab'],
            ['', str_repeat('x', 501)],
            ['Sonstiges', ''],
            ['Sonstiges', 'Sonstiges'],
            ['Sonstiges', str_repeat('x', 501)],
            [str_repeat('p', 121), ''],
            ['Elternabend / Veranstaltung', str_repeat('x', 490)],
        ];
        foreach ($invalidPresets as [$preset, $note]) {
            try {
                OvertimeCreditReasonPresets::resolvePresetAndReason($preset, $note);
                self::fail('Expected OvertimeCreditValidationException.');
            } catch (OvertimeCreditValidationException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testSameDayBillingAdjustmentPolicyGuardsAllBoundsAndSupportsMultiBlockAdjustment(): void
    {
        $policy = new SameDayBillingAdjustmentPolicy();
        $tz = new \DateTimeZone('Europe/Berlin');
        $today = new \DateTimeImmutable('2026-06-10', $tz);
        $now = new \DateTimeImmutable('2026-06-10 17:00', $tz);

        $b1 = new TimeInterval(new \DateTimeImmutable('2026-06-10 08:00', $tz), new \DateTimeImmutable('2026-06-10 12:00', $tz), WorkLocation::OnSite);
        $b2 = new TimeInterval(new \DateTimeImmutable('2026-06-10 13:00', $tz), new \DateTimeImmutable('2026-06-10 16:30', $tz), WorkLocation::OnSite);
        $brk = new TimeInterval(new \DateTimeImmutable('2026-06-10 10:00', $tz), new \DateTimeImmutable('2026-06-10 10:15', $tz));

        // Valid multi-block adjustment (start, end, and work location changed)
        $res = $policy->adjust(
            workDate: $today,
            today: $today,
            now: $now,
            status: PunchSessionStatus::CheckedOut,
            confirmationStatus: TimeEntryConfirmationStatus::ConfirmedByEmployee,
            currentBilledSegments: [$b1, $b2],
            physicalSegments: [$b1, $b2],
            breaks: [$brk],
            requestedBillingStart: new \DateTimeImmutable('2026-06-10 08:15', $tz),
            requestedBillingEnd: new \DateTimeImmutable('2026-06-10 16:15', $tz),
            truthfulnessConfirmed: true,
            reason: 'Vorbereitung im Homeoffice',
            isMinor: false,
            breakMode: BreakCalculationMode::MinuteExact,
            requestedSegmentWorkLocations: [1 => WorkLocation::Remote],
        );
        self::assertSame('08:15', $res->newBillingStart->format('H:i'));
        self::assertSame('16:15', $res->newBillingEnd?->format('H:i'));
        self::assertSame(WorkLocation::Remote, $res->adjustedSegments[1]->workLocation);

        // Open session end adjustment rejected
        try {
            $openSeg = new TimeInterval(new \DateTimeImmutable('2026-06-10 08:00', $tz), null);
            $policy->adjust($today, $today, $now, PunchSessionStatus::Working, TimeEntryConfirmationStatus::ConfirmedByEmployee, [$openSeg], [$openSeg], [], null, new \DateTimeImmutable('2026-06-10 12:00', $tz), true, 'Grund', false, BreakCalculationMode::MinuteExact);
            self::fail('Expected exception for billing end before checkout.');
        } catch (SameDayBillingAdjustmentValidationException) {
            self::addToAssertionCount(1);
        }

        // Open session start after now rejected
        try {
            $openSeg = new TimeInterval(new \DateTimeImmutable('2026-06-10 08:00', $tz), null);
            $policy->adjust($today, $today, $now, PunchSessionStatus::Working, TimeEntryConfirmationStatus::ConfirmedByEmployee, [$openSeg], [$openSeg], [], new \DateTimeImmutable('2026-06-10 18:00', $tz), null, true, 'Grund', false, BreakCalculationMode::MinuteExact);
            self::fail('Expected exception for billing start after now.');
        } catch (SameDayBillingAdjustmentValidationException) {
            self::addToAssertionCount(1);
        }

        // Error branches on checked-out multi-block record
        $cases = [
            // Past date
            ['workDate' => new \DateTimeImmutable('2026-06-09', $tz)],
            // Disputed confirmation
            ['confirmationStatus' => TimeEntryConfirmationStatus::DisputedByEmployee],
            // Not started
            ['status' => PunchSessionStatus::NotStarted],
            // Unconfirmed truthfulness
            ['truthfulnessConfirmed' => false],
            // Bare Sonstiges / too short / too long
            ['reason' => 'Sonstiges'],
            ['reason' => 'ab'],
            ['reason' => str_repeat('a', 501)],
            // Wrong day / before physical checkin / after first block end / after first break start
            ['start' => new \DateTimeImmutable('2026-06-09 08:15', $tz)],
            ['start' => new \DateTimeImmutable('2026-06-10 07:45', $tz)],
            ['start' => new \DateTimeImmutable('2026-06-10 12:30', $tz)],
            ['start' => new \DateTimeImmutable('2026-06-10 10:10', $tz)],
            // End wrong day / after physical checkout / before last block start
            ['end' => new \DateTimeImmutable('2026-06-11 16:00', $tz)],
            ['end' => new \DateTimeImmutable('2026-06-10 16:45', $tz)],
            ['end' => new \DateTimeImmutable('2026-06-10 12:30', $tz)],
            // No change
            ['start' => $b1->startAt, 'end' => $b2->endAt],
        ];

        foreach ($cases as $override) {
            try {
                $policy->adjust(
                    workDate: $override['workDate'] ?? $today,
                    today: $today,
                    now: $now,
                    status: $override['status'] ?? PunchSessionStatus::CheckedOut,
                    confirmationStatus: $override['confirmationStatus'] ?? TimeEntryConfirmationStatus::ConfirmedByEmployee,
                    currentBilledSegments: [$b1, $b2],
                    physicalSegments: [$b1, $b2],
                    breaks: [$brk],
                    requestedBillingStart: $override['start'] ?? new \DateTimeImmutable('2026-06-10 08:15', $tz),
                    requestedBillingEnd: $override['end'] ?? $b2->endAt,
                    truthfulnessConfirmed: $override['truthfulnessConfirmed'] ?? true,
                    reason: $override['reason'] ?? 'Gueltige Begruendung',
                    isMinor: false,
                    breakMode: BreakCalculationMode::MinuteExact,
                );
                self::fail('Expected SameDayBillingAdjustmentValidationException.');
            } catch (SameDayBillingAdjustmentValidationException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testBillingTimeChoiceEvaluatorAndTrackedWorkTimeCalculatorOvernightBranches(): void
    {
        $evaluator = new BillingTimeChoiceEvaluator();
        $tz = new \DateTimeZone('Europe/Berlin');
        $shift = new PlannedShiftForDay('2026-06-10', 8, 0, 14, 0);

        self::assertNull($evaluator->evaluateCheckIn(null, new \DateTimeImmutable('2026-06-10 07:45', $tz), 5));
        self::assertNull($evaluator->evaluateCheckIn($shift, new \DateTimeImmutable('2026-06-10 07:45', $tz), 5, isFlextimeDay: true));
        self::assertNull($evaluator->evaluateCheckOut($shift, new \DateTimeImmutable('2026-06-10 08:00', $tz), new \DateTimeImmutable('2026-06-10 14:30', $tz), null, 5, isFlextimeDay: true));

        // Start-only deviation -> 2 options
        $startOnly = $evaluator->evaluateCheckOut(
            $shift,
            new \DateTimeImmutable('2026-06-10 07:40', $tz),
            new \DateTimeImmutable('2026-06-10 14:00', $tz),
            BillingTimeChoice::Planned,
            5,
        );
        self::assertNotNull($startOnly);
        self::assertTrue($startOnly->shouldPrompt);
        self::assertCount(2, $startOnly->options);

        // Neither deviated -> 1 option, shouldPrompt false
        $noDev = $evaluator->evaluateCheckOut(
            $shift,
            new \DateTimeImmutable('2026-06-10 08:01', $tz),
            new \DateTimeImmutable('2026-06-10 13:59', $tz),
            null,
            5,
        );
        self::assertNotNull($noDev);
        self::assertFalse($noDev->shouldPrompt);
        self::assertCount(1, $noDev->options);

        // Both deviated + next-day suffix + spontaneous overtime without break for minor
        $overnightPrompt = $evaluator->evaluateCheckOut(
            $shift,
            new \DateTimeImmutable('2026-06-10 07:30', $tz),
            new \DateTimeImmutable('2026-06-11 00:15', $tz),
            null,
            5,
            stampedBreakMinutes: 0,
            isMinor: true,
        );
        self::assertNotNull($overnightPrompt);
        self::assertTrue($overnightPrompt->canUseSpontaneousOvertimeWithoutBreak);
        self::assertStringContainsString('(+1)', $overnightPrompt->options[1]->rangeLabel);

        self::assertSame('08:00', $evaluator->resolveBilledStart(new \DateTimeImmutable('2026-06-10 07:40', $tz), $shift, BillingTimeChoice::Planned)->format('H:i'));
        self::assertSame('07:40', $evaluator->resolveBilledStart(new \DateTimeImmutable('2026-06-10 07:40', $tz), $shift, BillingTimeChoice::Physical)->format('H:i'));

        // TrackedWorkTimeCalculator multi-block overnight fallback (2 blocks and 3 blocks)
        $calc = new TrackedWorkTimeCalculator();
        $nightBlock1 = new TimeInterval(new \DateTimeImmutable('2026-06-10 20:00', $tz), new \DateTimeImmutable('2026-06-10 23:00', $tz)); // 180m
        $nightBlock2 = new TimeInterval(new \DateTimeImmutable('2026-06-10 23:30', $tz), new \DateTimeImmutable('2026-06-11 03:30', $tz)); // 240m, 30m credited gap -> 420m total, 30m break credited = 0
        $res2Blocks = $calc->calculate([$nightBlock1, $nightBlock2], [], false, BreakCalculationMode::FullDeduction);
        self::assertSame(420, $res2Blocks->grossMinutes->value);
        self::assertSame(0, $res2Blocks->statutoryBreakMinutes->value);

        // 2 blocks where one block crosses 6h threshold itself (360m)
        $longNight1 = new TimeInterval(new \DateTimeImmutable('2026-06-10 18:00', $tz), new \DateTimeImmutable('2026-06-11 00:30', $tz)); // 390m -> 30m
        $longNight2 = new TimeInterval(new \DateTimeImmutable('2026-06-11 01:00', $tz), new \DateTimeImmutable('2026-06-11 02:00', $tz)); // 60m -> 0m
        $resLong2 = $calc->calculate([$longNight1, $longNight2], [], false, BreakCalculationMode::FullDeduction);
        self::assertSame(30, $resLong2->statutoryBreakMinutes->value);

        // 3 overnight blocks -> timestamp fallback 3+ loop
        $n1 = new TimeInterval(new \DateTimeImmutable('2026-06-10 19:00', $tz), new \DateTimeImmutable('2026-06-10 21:00', $tz)); // 120m
        $n2 = new TimeInterval(new \DateTimeImmutable('2026-06-10 21:20', $tz), new \DateTimeImmutable('2026-06-10 23:20', $tz)); // 120m (20m gap)
        $n3 = new TimeInterval(new \DateTimeImmutable('2026-06-10 23:35', $tz), new \DateTimeImmutable('2026-06-11 02:05', $tz)); // 150m (15m gap) -> 390m total, 35m gap credited => 0m statutory break
        $res3Blocks = $calc->calculate([$n1, $n2, $n3], [], false, BreakCalculationMode::FullDeduction);
        self::assertSame(390, $res3Blocks->grossMinutes->value);
        self::assertSame(0, $res3Blocks->statutoryBreakMinutes->value);

        // Invalid billed segment throws
        $this->expectException(\InvalidArgumentException::class);
        $evaluator->resolveBilledSegment(
            new \DateTimeImmutable('2026-06-10 15:00', $tz),
            new \DateTimeImmutable('2026-06-10 14:00', $tz),
            $shift,
            BillingTimeChoice::Physical,
            BillingTimeChoice::Planned,
        );
    }
}
