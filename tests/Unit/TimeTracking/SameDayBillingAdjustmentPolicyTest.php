<?php

declare(strict_types=1);

namespace App\Tests\Unit\TimeTracking;

use App\ShiftPlanning\Domain\BreakCalculationMode;
use App\TimeTracking\Domain\PunchSessionStatus;
use App\TimeTracking\Domain\SameDayBillingAdjustmentPolicy;
use App\TimeTracking\Domain\SameDayBillingAdjustmentValidationException;
use App\TimeTracking\Domain\TimeEntryConfirmationStatus;
use App\TimeTracking\Domain\TimeInterval;
use App\TimeTracking\Domain\TimeTrackingReasonPresets;
use PHPUnit\Framework\TestCase;

final class SameDayBillingAdjustmentPolicyTest extends TestCase
{
    public function testAllowsStartAdjustmentWithinPhysicalBoundsWhileWorking(): void
    {
        $utc = new \DateTimeZone('UTC');
        $policy = new SameDayBillingAdjustmentPolicy();

        $today = new \DateTimeImmutable('2026-12-17 00:00:00', $utc);
        $now = new \DateTimeImmutable('2026-12-17 11:00:00', $utc);

        $result = $policy->adjust(
            workDate: $today,
            today: $today,
            now: $now,
            status: PunchSessionStatus::Working,
            confirmationStatus: TimeEntryConfirmationStatus::NotModified,
            currentBilledSegments: [new TimeInterval(new \DateTimeImmutable('2026-12-17 07:30:00', $utc), null)],
            physicalSegments: [new TimeInterval(new \DateTimeImmutable('2026-12-17 07:15:00', $utc), null)],
            breaks: [],
            requestedBillingStart: new \DateTimeImmutable('2026-12-17 07:15:00', $utc),
            requestedBillingEnd: null,
            truthfulnessConfirmed: true,
            reason: 'Vorbereitung / Dienstuebergabe',
            isMinor: false,
            breakMode: BreakCalculationMode::MinuteExact,
        );

        self::assertSame('07:30', $result->previousBillingStart->format('H:i'));
        self::assertSame('07:15', $result->newBillingStart->format('H:i'));
        self::assertNull($result->newBillingEnd);
        self::assertSame('07:15', $result->adjustedSegments[0]->startAt->format('H:i'));
        self::assertNull($result->adjustedSegments[0]->endAt);
        self::assertSame('Vorbereitung / Dienstuebergabe', $result->confirmedReason);
    }

    public function testRecalculatesArbZgStatutoryBreakWhenAdjustmentCrossesSixHours(): void
    {
        $utc = new \DateTimeZone('UTC');
        $policy = new SameDayBillingAdjustmentPolicy();

        $today = new \DateTimeImmutable('2026-12-17 00:00:00', $utc);
        $now = new \DateTimeImmutable('2026-12-17 14:30:00', $utc);

        // Originally billed 08:00-14:00 (6h00 -> 0m statutory break), physical 07:30-14:00
        // Adjusting billing start to 07:30 -> 6h30 gross (390m) -> ArbZG statutory 30m break applies -> 360m net!
        $result = $policy->adjust(
            workDate: $today,
            today: $today,
            now: $now,
            status: PunchSessionStatus::CheckedOut,
            confirmationStatus: TimeEntryConfirmationStatus::NotModified,
            currentBilledSegments: [
                new TimeInterval(
                    new \DateTimeImmutable('2026-12-17 08:00:00', $utc),
                    new \DateTimeImmutable('2026-12-17 14:00:00', $utc),
                ),
            ],
            physicalSegments: [
                new TimeInterval(
                    new \DateTimeImmutable('2026-12-17 07:30:00', $utc),
                    new \DateTimeImmutable('2026-12-17 14:00:00', $utc),
                ),
            ],
            breaks: [],
            requestedBillingStart: new \DateTimeImmutable('2026-12-17 07:30:00', $utc),
            requestedBillingEnd: new \DateTimeImmutable('2026-12-17 14:00:00', $utc),
            truthfulnessConfirmed: true,
            reason: 'Spontane Vertretung',
            isMinor: false,
            breakMode: BreakCalculationMode::MinuteExact,
            plannedGrossMinutes: 360,
        );

        self::assertSame(390, $result->calculation->grossMinutes->toInt());
        self::assertSame(30, $result->calculation->statutoryBreakMinutes->toInt());
        self::assertSame(0, $result->calculation->effectiveBreakMinutes->toInt());
        self::assertSame(390, $result->calculation->netMinutes->toInt());
        self::assertTrue($result->calculation->statutoryBreakWarningTriggered);
        self::assertSame(30, $result->calculation->spontaneousOvertimeMinutes);
    }

    public function testRecalculatesMinorJArbSchGBreakWhenAdjustmentCrossesFourAndHalfHours(): void
    {
        $utc = new \DateTimeZone('UTC');
        $policy = new SameDayBillingAdjustmentPolicy();

        $today = new \DateTimeImmutable('2026-12-17 00:00:00', $utc);
        $now = new \DateTimeImmutable('2026-12-17 13:00:00', $utc);

        // Minor: billed 08:00-12:30 (270m -> 0m break), physical 07:30-12:30 -> adjust start to 07:30 (300m -> 30m JArbSchG break!)
        $result = $policy->adjust(
            workDate: $today,
            today: $today,
            now: $now,
            status: PunchSessionStatus::CheckedOut,
            confirmationStatus: TimeEntryConfirmationStatus::NotModified,
            currentBilledSegments: [
                new TimeInterval(
                    new \DateTimeImmutable('2026-12-17 08:00:00', $utc),
                    new \DateTimeImmutable('2026-12-17 12:30:00', $utc),
                ),
            ],
            physicalSegments: [
                new TimeInterval(
                    new \DateTimeImmutable('2026-12-17 07:30:00', $utc),
                    new \DateTimeImmutable('2026-12-17 12:30:00', $utc),
                ),
            ],
            breaks: [],
            requestedBillingStart: new \DateTimeImmutable('2026-12-17 07:30:00', $utc),
            requestedBillingEnd: null,
            truthfulnessConfirmed: true,
            reason: 'Vorbereitung / Dienstuebergabe',
            isMinor: true,
            breakMode: BreakCalculationMode::MinuteExact,
        );

        self::assertSame(300, $result->calculation->grossMinutes->toInt());
        self::assertSame(30, $result->calculation->statutoryBreakMinutes->toInt());
        self::assertSame(0, $result->calculation->effectiveBreakMinutes->toInt());
        self::assertSame(300, $result->calculation->netMinutes->toInt());
        self::assertTrue($result->calculation->statutoryBreakWarningTriggered);
    }

    public function testRejectsPastDate(): void
    {
        $utc = new \DateTimeZone('UTC');
        $policy = new SameDayBillingAdjustmentPolicy();

        $this->expectException(SameDayBillingAdjustmentValidationException::class);
        $this->expectExceptionMessage('ausschliesslich am aktuellen Arbeitstag');

        $policy->adjust(
            workDate: new \DateTimeImmutable('2026-12-16 00:00:00', $utc),
            today: new \DateTimeImmutable('2026-12-17 00:00:00', $utc),
            now: new \DateTimeImmutable('2026-12-17 10:00:00', $utc),
            status: PunchSessionStatus::CheckedOut,
            confirmationStatus: TimeEntryConfirmationStatus::NotModified,
            currentBilledSegments: [
                new TimeInterval(
                    new \DateTimeImmutable('2026-12-16 07:30:00', $utc),
                    new \DateTimeImmutable('2026-12-16 16:00:00', $utc),
                ),
            ],
            physicalSegments: [
                new TimeInterval(
                    new \DateTimeImmutable('2026-12-16 07:15:00', $utc),
                    new \DateTimeImmutable('2026-12-16 16:00:00', $utc),
                ),
            ],
            breaks: [],
            requestedBillingStart: new \DateTimeImmutable('2026-12-16 07:15:00', $utc),
            requestedBillingEnd: null,
            truthfulnessConfirmed: true,
            reason: 'Spontane Vertretung',
            isMinor: false,
            breakMode: BreakCalculationMode::MinuteExact,
        );
    }

    public function testRejectsWhenPendingLeitungConfirmation(): void
    {
        $utc = new \DateTimeZone('UTC');
        $policy = new SameDayBillingAdjustmentPolicy();
        $today = new \DateTimeImmutable('2026-12-17 00:00:00', $utc);

        $this->expectException(SameDayBillingAdjustmentValidationException::class);
        $this->expectExceptionMessage('offene Leitungs-Korrektur');

        $policy->adjust(
            workDate: $today,
            today: $today,
            now: new \DateTimeImmutable('2026-12-17 16:30:00', $utc),
            status: PunchSessionStatus::CheckedOut,
            confirmationStatus: TimeEntryConfirmationStatus::PendingEmployeeConfirmation,
            currentBilledSegments: [
                new TimeInterval(
                    new \DateTimeImmutable('2026-12-17 07:30:00', $utc),
                    new \DateTimeImmutable('2026-12-17 16:00:00', $utc),
                ),
            ],
            physicalSegments: [
                new TimeInterval(
                    new \DateTimeImmutable('2026-12-17 07:15:00', $utc),
                    new \DateTimeImmutable('2026-12-17 16:00:00', $utc),
                ),
            ],
            breaks: [],
            requestedBillingStart: new \DateTimeImmutable('2026-12-17 07:15:00', $utc),
            requestedBillingEnd: null,
            truthfulnessConfirmed: true,
            reason: 'Spontane Vertretung',
            isMinor: false,
            breakMode: BreakCalculationMode::MinuteExact,
        );
    }

    public function testRejectsStartBeforePhysicalCheckIn(): void
    {
        $utc = new \DateTimeZone('UTC');
        $policy = new SameDayBillingAdjustmentPolicy();
        $today = new \DateTimeImmutable('2026-12-17 00:00:00', $utc);

        $this->expectException(SameDayBillingAdjustmentValidationException::class);
        $this->expectExceptionMessage('physischen Check-in');

        $policy->adjust(
            workDate: $today,
            today: $today,
            now: new \DateTimeImmutable('2026-12-17 12:00:00', $utc),
            status: PunchSessionStatus::Working,
            confirmationStatus: TimeEntryConfirmationStatus::NotModified,
            currentBilledSegments: [new TimeInterval(new \DateTimeImmutable('2026-12-17 07:30:00', $utc), null)],
            physicalSegments: [new TimeInterval(new \DateTimeImmutable('2026-12-17 07:15:00', $utc), null)],
            breaks: [],
            requestedBillingStart: new \DateTimeImmutable('2026-12-17 07:10:00', $utc),
            requestedBillingEnd: null,
            truthfulnessConfirmed: true,
            reason: 'Spontane Vertretung',
            isMinor: false,
            breakMode: BreakCalculationMode::MinuteExact,
        );
    }

    public function testRejectsStartAfterFirstBreakStart(): void
    {
        $utc = new \DateTimeZone('UTC');
        $policy = new SameDayBillingAdjustmentPolicy();
        $today = new \DateTimeImmutable('2026-12-17 00:00:00', $utc);

        $this->expectException(SameDayBillingAdjustmentValidationException::class);
        $this->expectExceptionMessage('ersten Pause');

        $policy->adjust(
            workDate: $today,
            today: $today,
            now: new \DateTimeImmutable('2026-12-17 13:00:00', $utc),
            status: PunchSessionStatus::Working,
            confirmationStatus: TimeEntryConfirmationStatus::NotModified,
            currentBilledSegments: [new TimeInterval(new \DateTimeImmutable('2026-12-17 07:30:00', $utc), null)],
            physicalSegments: [new TimeInterval(new \DateTimeImmutable('2026-12-17 07:15:00', $utc), null)],
            breaks: [
                new TimeInterval(
                    new \DateTimeImmutable('2026-12-17 12:00:00', $utc),
                    new \DateTimeImmutable('2026-12-17 12:30:00', $utc),
                ),
            ],
            requestedBillingStart: new \DateTimeImmutable('2026-12-17 12:05:00', $utc),
            requestedBillingEnd: null,
            truthfulnessConfirmed: true,
            reason: 'Spontane Vertretung',
            isMinor: false,
            breakMode: BreakCalculationMode::MinuteExact,
        );
    }

    public function testRejectsEndAdjustmentWhileStillWorking(): void
    {
        $utc = new \DateTimeZone('UTC');
        $policy = new SameDayBillingAdjustmentPolicy();
        $today = new \DateTimeImmutable('2026-12-17 00:00:00', $utc);

        $this->expectException(SameDayBillingAdjustmentValidationException::class);
        $this->expectExceptionMessage('erst nach dem Auschecken');

        $policy->adjust(
            workDate: $today,
            today: $today,
            now: new \DateTimeImmutable('2026-12-17 13:00:00', $utc),
            status: PunchSessionStatus::Working,
            confirmationStatus: TimeEntryConfirmationStatus::NotModified,
            currentBilledSegments: [new TimeInterval(new \DateTimeImmutable('2026-12-17 07:30:00', $utc), null)],
            physicalSegments: [new TimeInterval(new \DateTimeImmutable('2026-12-17 07:15:00', $utc), null)],
            breaks: [],
            requestedBillingStart: new \DateTimeImmutable('2026-12-17 07:15:00', $utc),
            requestedBillingEnd: new \DateTimeImmutable('2026-12-17 13:00:00', $utc),
            truthfulnessConfirmed: true,
            reason: 'Spontane Vertretung',
            isMinor: false,
            breakMode: BreakCalculationMode::MinuteExact,
        );
    }

    public function testRejectsEndAfterPhysicalCheckOut(): void
    {
        $utc = new \DateTimeZone('UTC');
        $policy = new SameDayBillingAdjustmentPolicy();
        $today = new \DateTimeImmutable('2026-12-17 00:00:00', $utc);

        $this->expectException(SameDayBillingAdjustmentValidationException::class);
        $this->expectExceptionMessage('physischen Check-out');

        $policy->adjust(
            workDate: $today,
            today: $today,
            now: new \DateTimeImmutable('2026-12-17 16:30:00', $utc),
            status: PunchSessionStatus::CheckedOut,
            confirmationStatus: TimeEntryConfirmationStatus::NotModified,
            currentBilledSegments: [
                new TimeInterval(
                    new \DateTimeImmutable('2026-12-17 07:30:00', $utc),
                    new \DateTimeImmutable('2026-12-17 16:00:00', $utc),
                ),
            ],
            physicalSegments: [
                new TimeInterval(
                    new \DateTimeImmutable('2026-12-17 07:15:00', $utc),
                    new \DateTimeImmutable('2026-12-17 16:10:00', $utc),
                ),
            ],
            breaks: [],
            requestedBillingStart: null,
            requestedBillingEnd: new \DateTimeImmutable('2026-12-17 16:15:00', $utc),
            truthfulnessConfirmed: true,
            reason: 'Eltern spaet abgeholt / Uebergabe',
            isMinor: false,
            breakMode: BreakCalculationMode::MinuteExact,
        );
    }

    public function testRejectsEndBeforeLastBreakEnd(): void
    {
        $utc = new \DateTimeZone('UTC');
        $policy = new SameDayBillingAdjustmentPolicy();
        $today = new \DateTimeImmutable('2026-12-17 00:00:00', $utc);

        $this->expectException(SameDayBillingAdjustmentValidationException::class);
        $this->expectExceptionMessage('letzten Pause');

        $policy->adjust(
            workDate: $today,
            today: $today,
            now: new \DateTimeImmutable('2026-12-17 16:30:00', $utc),
            status: PunchSessionStatus::CheckedOut,
            confirmationStatus: TimeEntryConfirmationStatus::NotModified,
            currentBilledSegments: [
                new TimeInterval(
                    new \DateTimeImmutable('2026-12-17 07:30:00', $utc),
                    new \DateTimeImmutable('2026-12-17 16:00:00', $utc),
                ),
            ],
            physicalSegments: [
                new TimeInterval(
                    new \DateTimeImmutable('2026-12-17 07:15:00', $utc),
                    new \DateTimeImmutable('2026-12-17 16:10:00', $utc),
                ),
            ],
            breaks: [
                new TimeInterval(
                    new \DateTimeImmutable('2026-12-17 12:00:00', $utc),
                    new \DateTimeImmutable('2026-12-17 12:45:00', $utc),
                ),
            ],
            requestedBillingStart: null,
            requestedBillingEnd: new \DateTimeImmutable('2026-12-17 12:30:00', $utc),
            truthfulnessConfirmed: true,
            reason: 'Sonstige Klaerung',
            isMinor: false,
            breakMode: BreakCalculationMode::MinuteExact,
        );
    }

    public function testRejectsWithoutTruthfulnessConfirmationOrShortReasonOrNoChange(): void
    {
        $utc = new \DateTimeZone('UTC');
        $policy = new SameDayBillingAdjustmentPolicy();
        $today = new \DateTimeImmutable('2026-12-17 00:00:00', $utc);
        $now = new \DateTimeImmutable('2026-12-17 12:00:00', $utc);
        $billed = [new TimeInterval(new \DateTimeImmutable('2026-12-17 07:30:00', $utc), null)];
        $physical = [new TimeInterval(new \DateTimeImmutable('2026-12-17 07:15:00', $utc), null)];

        try {
            $policy->adjust($today, $today, $now, PunchSessionStatus::Working, TimeEntryConfirmationStatus::NotModified, $billed, $physical, [], new \DateTimeImmutable('2026-12-17 07:15:00', $utc), null, false, 'Spontane Vertretung', false, BreakCalculationMode::MinuteExact);
            self::fail('Expected truthfulness validation error.');
        } catch (SameDayBillingAdjustmentValidationException $e) {
            self::assertStringContainsString('tatsaechlich gearbeitet', $e->getMessage());
        }

        try {
            $policy->adjust($today, $today, $now, PunchSessionStatus::Working, TimeEntryConfirmationStatus::NotModified, $billed, $physical, [], new \DateTimeImmutable('2026-12-17 07:15:00', $utc), null, true, 'ab', false, BreakCalculationMode::MinuteExact);
            self::fail('Expected short reason validation error.');
        } catch (SameDayBillingAdjustmentValidationException $e) {
            self::assertStringContainsString('mind. 3 Zeichen', $e->getMessage());
        }

        try {
            $policy->adjust($today, $today, $now, PunchSessionStatus::Working, TimeEntryConfirmationStatus::NotModified, $billed, $physical, [], new \DateTimeImmutable('2026-12-17 07:15:00', $utc), null, true, 'Sonstiges', false, BreakCalculationMode::MinuteExact);
            self::fail('Expected bare Sonstiges validation error.');
        } catch (SameDayBillingAdjustmentValidationException $e) {
            self::assertStringContainsString('Sonstiges', $e->getMessage());
            self::assertStringContainsString('mind. 3 Zeichen', $e->getMessage());
        }

        try {
            $policy->adjust($today, $today, $now, PunchSessionStatus::Working, TimeEntryConfirmationStatus::NotModified, $billed, $physical, [], new \DateTimeImmutable('2026-12-17 07:30:00', $utc), null, true, 'Spontane Vertretung', false, BreakCalculationMode::MinuteExact);
            self::fail('Expected unchanged timestamps error.');
        } catch (SameDayBillingAdjustmentValidationException $e) {
            self::assertStringContainsString('mindestens den Abrechnungsbeginn', $e->getMessage());
        }
    }

    public function testCombinePresetAndNoteHandlesAllCombinations(): void
    {
        self::assertNull(TimeTrackingReasonPresets::combinePresetAndNote(null, null));
        self::assertNull(TimeTrackingReasonPresets::combinePresetAndNote('   ', '  '));
        self::assertSame('Spontane Vertretung', TimeTrackingReasonPresets::combinePresetAndNote('Spontane Vertretung', ''));
        self::assertSame('Spontane Vertretung: Krippe geoeffnet', TimeTrackingReasonPresets::combinePresetAndNote('Spontane Vertretung', 'Krippe geoeffnet'));
        self::assertSame('Kind akut betreut / Uebergabe', TimeTrackingReasonPresets::combinePresetAndNote('Kind akut betreut / Uebergabe', ''));
        self::assertSame('Elterngespraech ging laenger: Eingew.-Rueckmeldung', TimeTrackingReasonPresets::combinePresetAndNote('Elterngespraech ging laenger', 'Eingew.-Rueckmeldung'));
        self::assertSame('Eigene Notiz', TimeTrackingReasonPresets::combinePresetAndNote('Sonstiges', 'Eigene Notiz'));
        self::assertSame('Nur Freitext', TimeTrackingReasonPresets::combinePresetAndNote(null, 'Nur Freitext'));

        foreach (
            [
                ['Sonstiges', ''],
                ['Sonstiges', '  '],
                ['Sonstiges', 'ab'],
                [null, 'Sonstiges'],
                ['', 'sonstiges'],
            ] as [$preset, $note]
        ) {
            try {
                TimeTrackingReasonPresets::combinePresetAndNote($preset, $note);
                self::fail(sprintf('Expected validation exception for preset=%s note=%s', var_export($preset, true), var_export($note, true)));
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('Bei Auswahl von "Sonstiges" ist eine eigene Begruendung erforderlich', $e->getMessage());
            }
        }
    }

    public function testReasonPresetCatalogContainsExpectedKitaReasons(): void
    {
        // @phpstan-ignore staticMethod.alreadyNarrowedType
        self::assertSame([
            'Spontane Vertretung',
            'Vorbereitung / Dienstuebergabe',
            'Fruehdienst / Kind uebernommen',
            'Elterngespraech vor Dienstbeginn',
            'Anordnung Leitung',
            'Sonstiges',
        ], TimeTrackingReasonPresets::EARLY_CHECK_IN);

        $expectedCheckoutAndAdjustmentPresets = [
            'Kind akut betreut / Uebergabe',
            'Elterngespraech ging laenger',
            'Eltern spaet abgeholt / Aufsichtspflicht',
            'Abloesung verspaetet',
            'Spontane Vertretung',
            'Vorbereitung / Dienstuebergabe',
            'Team- / Dienstbesprechung',
            'Anordnung Leitung',
            'Sonstiges',
        ];

        // @phpstan-ignore staticMethod.alreadyNarrowedType
        self::assertSame($expectedCheckoutAndAdjustmentPresets, TimeTrackingReasonPresets::LATE_CHECK_OUT);
        // @phpstan-ignore staticMethod.alreadyNarrowedType
        self::assertSame($expectedCheckoutAndAdjustmentPresets, TimeTrackingReasonPresets::SPONTANEOUS_NO_BREAK);
        // @phpstan-ignore staticMethod.alreadyNarrowedType
        self::assertSame($expectedCheckoutAndAdjustmentPresets, TimeTrackingReasonPresets::SAME_DAY_ADJUSTMENT);
        self::assertContains('Kind akut betreut / Uebergabe', TimeTrackingReasonPresets::LATE_CHECK_OUT);
        self::assertContains('Elterngespraech ging laenger', TimeTrackingReasonPresets::LATE_CHECK_OUT);
    }
}
