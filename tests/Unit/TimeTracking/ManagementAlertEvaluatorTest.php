<?php

declare(strict_types=1);

namespace App\Tests\Unit\TimeTracking;

use App\TimeTracking\Domain\ManagementAlertEvaluator;
use App\TimeTracking\Domain\ManagementAlertRecordInput;
use App\TimeTracking\Domain\ManagementAlertType;
use PHPUnit\Framework\TestCase;

final class ManagementAlertEvaluatorTest extends TestCase
{
    public function testAlertsFireAtExactConfiguredThresholdsAndIgnoreEntriesOutsideWindow(): void
    {
        $evaluator = new ManagementAlertEvaluator();
        $referenceDate = new \DateTimeImmutable('2026-06-30', new \DateTimeZone('UTC'));

        $records = [
            // Staff A: 3 break warnings inside 30-day window (total 90 min spontaneous overtime < 120 threshold)
            new ManagementAlertRecordInput('staff-a', 'Mitarbeiter A', 'Krippe', '2026-06-10', true, 30, 'Vertretung'),
            new ManagementAlertRecordInput('staff-a', 'Mitarbeiter A', 'Krippe', '2026-06-18', true, 30, 'Elterngespraech'),
            new ManagementAlertRecordInput('staff-a', 'Mitarbeiter A', 'Krippe', '2026-06-29', true, 30, 'Kind verspaetet'),
            // Staff A: 1 older break warning outside 30-day window (2026-05-20) -> MUST be ignored!
            new ManagementAlertRecordInput('staff-a', 'Mitarbeiter A', 'Krippe', '2026-05-20', true, 60, 'Alt'),

            // Staff B: only 2 break warnings (< 3 threshold), but 120 min spontaneous overtime (>= 120 threshold)
            new ManagementAlertRecordInput('staff-b', 'Mitarbeiter B', 'Elementar', '2026-06-15', true, 60, 'Uebergabe'),
            new ManagementAlertRecordInput('staff-b', 'Mitarbeiter B', 'Elementar', '2026-06-25', true, 60, 'Notdienst'),

            // Staff C: below both thresholds -> no alert
            new ManagementAlertRecordInput('staff-c', 'Mitarbeiter C', 'Hort', '2026-06-20', false, 45, 'Kurz laenger'),
        ];

        $alerts = $evaluator->evaluate(
            records: $records,
            referenceDate: $referenceDate,
            alertWindowDays: 30,
            breakWarningAlertThresholdCount: 3,
            spontaneousOvertimeAlertThresholdMinutes: 120,
        );

        self::assertCount(2, $alerts);

        self::assertSame('staff-a', $alerts[0]->staffId);
        self::assertSame(ManagementAlertType::BreakWarningFrequency, $alerts[0]->type);
        self::assertSame(3, $alerts[0]->observedValue);
        self::assertSame(3, $alerts[0]->thresholdValue);
        self::assertSame(30, $alerts[0]->windowDays);
        self::assertCount(3, $alerts[0]->recentEntries);
        self::assertSame('2026-06-29', $alerts[0]->recentEntries[0]['dateIso']);

        self::assertSame('staff-b', $alerts[1]->staffId);
        self::assertSame(ManagementAlertType::SpontaneousOvertimeVolume, $alerts[1]->type);
        self::assertSame(120, $alerts[1]->observedValue);
        self::assertSame(120, $alerts[1]->thresholdValue);
        self::assertSame(30, $alerts[1]->windowDays);
        self::assertCount(2, $alerts[1]->recentEntries);
    }

    public function testNoAlertsEmittedWhenAllEmployeesStayBelowThresholds(): void
    {
        $evaluator = new ManagementAlertEvaluator();
        $referenceDate = new \DateTimeImmutable('2026-06-30', new \DateTimeZone('UTC'));

        $records = [
            new ManagementAlertRecordInput('staff-a', 'Mitarbeiter A', null, '2026-06-20', true, 30, 'Grund 1'),
            new ManagementAlertRecordInput('staff-a', 'Mitarbeiter A', null, '2026-06-21', true, 30, 'Grund 2'),
        ];

        $alerts = $evaluator->evaluate(
            records: $records,
            referenceDate: $referenceDate,
            alertWindowDays: 30,
            breakWarningAlertThresholdCount: 3,
            spontaneousOvertimeAlertThresholdMinutes: 120,
        );

        self::assertSame([], $alerts);
    }

    public function testEarlyStartMinutesTriggerOvertimeAlertSymmetricallyWithoutDoubleCounting(): void
    {
        $evaluator = new ManagementAlertEvaluator();
        $referenceDate = new \DateTimeImmutable('2026-06-30', new \DateTimeZone('UTC'));

        $records = [
            // Day 1: still working / early check-in only -> 30 min early start with reason
            new ManagementAlertRecordInput(
                staffId: 'staff-early',
                staffDisplayName: 'Mitarbeiter Frueh',
                areaName: 'Krippe',
                workDateIso: '2026-06-28',
                statutoryBreakWarningTriggered: false,
                spontaneousOvertimeMinutes: 0,
                spontaneousOvertimeReason: null,
                earlyStartMinutes: 30,
                earlyStartReason: 'Spontane Vertretung',
            ),
            // Day 2: early check-in (20 min) + late check-out (total 35 min spontaneous) -> must count 35 min, NOT 55 min!
            new ManagementAlertRecordInput(
                staffId: 'staff-early',
                staffDisplayName: 'Mitarbeiter Frueh',
                areaName: 'Krippe',
                workDateIso: '2026-06-29',
                statutoryBreakWarningTriggered: false,
                spontaneousOvertimeMinutes: 35,
                spontaneousOvertimeReason: 'Eltern spaet abgeholt / Uebergabe',
                earlyStartMinutes: 20,
                earlyStartReason: 'Vorbereitung / Dienstuebergabe',
            ),
        ];

        $alerts = $evaluator->evaluate(
            records: $records,
            referenceDate: $referenceDate,
            alertWindowDays: 30,
            breakWarningAlertThresholdCount: 3,
            spontaneousOvertimeAlertThresholdMinutes: 60,
        );

        self::assertCount(1, $alerts);
        self::assertSame(ManagementAlertType::SpontaneousOvertimeVolume, $alerts[0]->type);
        self::assertSame(65, $alerts[0]->observedValue);
        self::assertStringContainsString('Vorbereitung / Dienstuebergabe', (string) $alerts[0]->recentEntries[0]['reason']);
        self::assertStringContainsString('Eltern spaet abgeholt / Uebergabe', (string) $alerts[0]->recentEntries[0]['reason']);
        self::assertStringContainsString('Frueher Beginn: Spontane Vertretung', (string) $alerts[0]->recentEntries[1]['reason']);
    }
}
