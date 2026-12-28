<?php

declare(strict_types=1);

namespace App\Tests\Unit\ShiftPlanning;

use App\Contracts\Automation\CoverageStatus;
use App\Contracts\Automation\CoverageWindowIssue;
use App\Contracts\Automation\DayRuleCoverageFinding;
use App\Contracts\Automation\WeekCoverageReport;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\PlanningCellState;
use App\ShiftPlanning\Domain\LiveWarningFormatter;
use PHPUnit\Framework\TestCase;

final class LiveWarningFormatterTest extends TestCase
{
    public function testFormatsCompactDayGroupedChipsAndDeduplicatesScopeAndTimeRange(): void
    {
        $report = new WeekCoverageReport(
            weekNumber: 1,
            violationCount: 3,
            belowIdealCount: 0,
            optimalCount: 1,
            holidaySkippedCount: 0,
            findings: [
                new DayRuleCoverageFinding(
                    ruleId: 'r-early',
                    ruleName: 'Fruehdienst (Mindestbesetzung)',
                    areaId: null,
                    areaName: null,
                    dayOfWeek: 1,
                    windowStartFormatted: '06:15',
                    windowEndFormatted: '07:30',
                    minStaff: 1,
                    idealStaff: null,
                    maxStaff: null,
                    minQualifiedAdults: 1,
                    requireKeyHolder: true,
                    minObservedStaff: 0,
                    maxObservedStaff: 0,
                    minObservedQualifiedAdults: 0,
                    keyHolderCovered: false,
                    status: CoverageStatus::Violation,
                    issues: [
                        new CoverageWindowIssue(
                            startFormatted: '06:15',
                            endFormatted: '07:30',
                            observedStaff: 0,
                            observedQualifiedAdults: 0,
                            keyHolderCovered: false,
                            reason: '0 statt mind. 1, 0 statt mind. 1 qual. Fach-/Ergaenzungskraft, kein Schluesseltraeger',
                            isHardViolation: true,
                        ),
                    ],
                ),
                new DayRuleCoverageFinding(
                    ruleId: 'r-core',
                    ruleName: 'Kernzeit',
                    areaId: 'area-1',
                    areaName: 'Gruppe Sonne',
                    dayOfWeek: 1,
                    windowStartFormatted: '08:00',
                    windowEndFormatted: '14:00',
                    minStaff: 2,
                    idealStaff: 3,
                    maxStaff: null,
                    minQualifiedAdults: 1,
                    requireKeyHolder: false,
                    minObservedStaff: 1,
                    maxObservedStaff: 1,
                    minObservedQualifiedAdults: 1,
                    keyHolderCovered: true,
                    status: CoverageStatus::Violation,
                    issues: [
                        new CoverageWindowIssue(
                            startFormatted: '08:00',
                            endFormatted: '14:00',
                            observedStaff: 1,
                            observedQualifiedAdults: 1,
                            keyHolderCovered: true,
                            reason: '1 statt mind. 2',
                            isHardViolation: true,
                        ),
                    ],
                ),
                new DayRuleCoverageFinding(
                    ruleId: 'r-late-tue',
                    ruleName: 'Spaetdienst (Gesamthaus)',
                    areaId: null,
                    areaName: null,
                    dayOfWeek: 2,
                    windowStartFormatted: '15:00',
                    windowEndFormatted: '17:00',
                    minStaff: 2,
                    idealStaff: null,
                    maxStaff: null,
                    minQualifiedAdults: 0,
                    requireKeyHolder: false,
                    minObservedStaff: 0,
                    maxObservedStaff: 0,
                    minObservedQualifiedAdults: 0,
                    keyHolderCovered: true,
                    status: CoverageStatus::Violation,
                    issues: [
                        new CoverageWindowIssue(
                            startFormatted: '15:00',
                            endFormatted: '17:00',
                            observedStaff: 0,
                            observedQualifiedAdults: 0,
                            keyHolderCovered: true,
                            reason: '0 statt mind. 2',
                            isHardViolation: true,
                        ),
                    ],
                ),
                new DayRuleCoverageFinding(
                    ruleId: 'r-ok',
                    ruleName: 'Mittag',
                    areaId: null,
                    areaName: null,
                    dayOfWeek: 3,
                    windowStartFormatted: '12:00',
                    windowEndFormatted: '13:00',
                    minStaff: 1,
                    idealStaff: null,
                    maxStaff: null,
                    minQualifiedAdults: 0,
                    requireKeyHolder: false,
                    minObservedStaff: 2,
                    maxObservedStaff: 2,
                    minObservedQualifiedAdults: 2,
                    keyHolderCovered: true,
                    status: CoverageStatus::Optimal,
                    issues: [],
                ),
            ],
        );

        $formatter = new LiveWarningFormatter();
        $result = $formatter->format(
            coverageReport: $report,
            employeeValidationWarnings: [
                ['staffName' => 'Anna Muster', 'message' => 'Vorwoche So -> Mo: Ruhezeit unter 11 Stunden.'],
                ['staffName' => 'Ignoriert', 'message' => '   '],
            ],
        );

        self::assertSame(4, $result['totalCount']);
        self::assertCount(2, $result['dayGroups']);

        $mon = $result['dayGroups'][0];
        self::assertSame(1, $mon['dayOfWeek']);
        self::assertSame('Mo', $mon['dayLabel']);
        self::assertCount(2, $mon['items']);

        self::assertSame('Fruehdienst (0/1)', $mon['items'][0]['shortLabel']);
        self::assertSame('Mo - Fruehdienst', $mon['items'][0]['detailTitle']);
        self::assertSame(
            'Gesamthaus, 06:15-07:30: Es fehlen 1 Person, 1 qual. Fach-/Ergaenzungskraft und 1 Schluesseltraeger.',
            $mon['items'][0]['detailText'],
        );
        self::assertSame(1, substr_count($mon['items'][0]['plainSummary'], 'Gesamthaus'));
        self::assertSame(1, substr_count($mon['items'][0]['plainSummary'], '06:15-07:30'));

        self::assertSame('Kernzeit - Gruppe Sonne (1/2)', $mon['items'][1]['shortLabel']);
        self::assertSame(
            'Gruppe Sonne, 08:00-14:00: Es fehlt 1 Person.',
            $mon['items'][1]['detailText'],
        );

        $tue = $result['dayGroups'][1];
        self::assertSame(2, $tue['dayOfWeek']);
        self::assertSame('Di', $tue['dayLabel']);
        self::assertSame('Spaetdienst (0/2)', $tue['items'][0]['shortLabel']);
        self::assertSame(
            'Gesamthaus, 15:00-17:00: Es fehlen 2 Personen.',
            $tue['items'][0]['detailText'],
        );

        self::assertCount(1, $result['employeeWarnings']);
        self::assertSame(
            'Anna Muster: Vorwoche So -> Mo: Ruhezeit unter 11 Stunden.',
            $result['employeeWarnings'][0]['plainSummary'],
        );
    }

    public function testFormatsKeyHolderOnlyQualifiedOnlyMaxStaffMultiWindowAndEmptyIssues(): void
    {
        $formatter = new LiveWarningFormatter();

        $keyHolderOnly = new DayRuleCoverageFinding(
            ruleId: 'r-key',
            ruleName: 'Fruehdienst',
            areaId: null,
            areaName: null,
            dayOfWeek: 1,
            windowStartFormatted: '06:30',
            windowEndFormatted: '07:30',
            minStaff: 1,
            idealStaff: null,
            maxStaff: null,
            minQualifiedAdults: 0,
            requireKeyHolder: true,
            minObservedStaff: 1,
            maxObservedStaff: 1,
            minObservedQualifiedAdults: 1,
            keyHolderCovered: false,
            status: CoverageStatus::Violation,
            issues: [
                new CoverageWindowIssue('06:30', '07:30', 1, 1, false, 'kein Schluesseltraeger', true),
            ],
        );
        $keyChip = $formatter->formatCoverageFinding($keyHolderOnly, 'Mo', 0);
        self::assertSame('Fruehdienst (Schluessel fehlt)', $keyChip['shortLabel']);
        self::assertSame('Gesamthaus, 06:30-07:30: Es fehlt 1 Schluesseltraeger.', $keyChip['detailText']);

        $qualifiedOnly = new DayRuleCoverageFinding(
            ruleId: 'r-qual',
            ruleName: 'Kernzeit Gruppe A',
            areaId: 'a1',
            areaName: 'Gruppe A',
            dayOfWeek: 2,
            windowStartFormatted: '09:00',
            windowEndFormatted: '12:00',
            minStaff: 2,
            idealStaff: null,
            maxStaff: null,
            minQualifiedAdults: 2,
            requireKeyHolder: false,
            minObservedStaff: 2,
            maxObservedStaff: 2,
            minObservedQualifiedAdults: 0,
            keyHolderCovered: true,
            status: CoverageStatus::Violation,
            issues: [
                new CoverageWindowIssue('09:00', '12:00', 2, 0, true, '0 statt mind. 2 qual. Fach-/Ergaenzungskraft', true),
            ],
        );
        $qualChip = $formatter->formatCoverageFinding($qualifiedOnly, 'Di', 0);
        self::assertSame('Kernzeit Gruppe A (0/2 Fachkr.)', $qualChip['shortLabel']);
        self::assertSame('Gruppe A, 09:00-12:00: Es fehlen 2 qual. Fach-/Ergaenzungskraefte.', $qualChip['detailText']);

        $overMax = new DayRuleCoverageFinding(
            ruleId: 'r-max',
            ruleName: 'Nachmittag',
            areaId: null,
            areaName: null,
            dayOfWeek: 3,
            windowStartFormatted: '14:00',
            windowEndFormatted: '16:00',
            minStaff: 1,
            idealStaff: null,
            maxStaff: 3,
            minQualifiedAdults: 0,
            requireKeyHolder: false,
            minObservedStaff: 4,
            maxObservedStaff: 4,
            minObservedQualifiedAdults: 2,
            keyHolderCovered: true,
            status: CoverageStatus::Violation,
            issues: [
                new CoverageWindowIssue('14:00', '16:00', 4, 2, true, '4 statt max. 3', true),
            ],
        );
        $maxChip = $formatter->formatCoverageFinding($overMax, 'Mi', 0);
        self::assertSame('Nachmittag (4/max. 3)', $maxChip['shortLabel']);
        self::assertSame('Gesamthaus, 14:00-16:00: Zu viele Personen eingeplant: 1 Person ueber dem Maximum (max. 3).', $maxChip['detailText']);

        $multiWindow = new DayRuleCoverageFinding(
            ruleId: 'r-multi',
            ruleName: 'Randzeit',
            areaId: null,
            areaName: null,
            dayOfWeek: 4,
            windowStartFormatted: '07:00',
            windowEndFormatted: '09:00',
            minStaff: 2,
            idealStaff: null,
            maxStaff: null,
            minQualifiedAdults: 0,
            requireKeyHolder: false,
            minObservedStaff: 1,
            maxObservedStaff: 2,
            minObservedQualifiedAdults: 1,
            keyHolderCovered: true,
            status: CoverageStatus::Violation,
            issues: [
                new CoverageWindowIssue('07:00', '07:30', 1, 1, true, '1 statt mind. 2', true),
                new CoverageWindowIssue('08:30', '09:00', 1, 1, true, '1 statt mind. 2', true),
            ],
        );
        $multiChip = $formatter->formatCoverageFinding($multiWindow, 'Do', 0);
        self::assertSame(
            'Gesamthaus - 07:00-07:30: Es fehlt 1 Person. 08:30-09:00: Es fehlt 1 Person.',
            $multiChip['detailText'],
        );

        $noIssues = new DayRuleCoverageFinding(
            ruleId: 'r-empty',
            ruleName: '',
            areaId: null,
            areaName: null,
            dayOfWeek: 5,
            windowStartFormatted: '08:00',
            windowEndFormatted: '10:00',
            minStaff: 1,
            idealStaff: null,
            maxStaff: null,
            minQualifiedAdults: 0,
            requireKeyHolder: false,
            minObservedStaff: 1,
            maxObservedStaff: 1,
            minObservedQualifiedAdults: 1,
            keyHolderCovered: true,
            status: CoverageStatus::Violation,
            issues: [],
        );
        $emptyChip = $formatter->formatCoverageFinding($noIssues, 'Fr', 0);
        self::assertSame('Besetzung (1/1)', $emptyChip['shortLabel']);
        self::assertSame('Gesamthaus, 08:00-10:00: Besetzungsregel nicht erfuellt.', $emptyChip['detailText']);
    }

    public function testEmptyDayEntryRecordNeverRetainsPinnedOrManualState(): void
    {
        $pinnedEmpty = new DayEntryRecord(
            dayOfWeek: 1,
            planningState: PlanningCellState::Pinned,
        );
        self::assertSame(PlanningCellState::Auto, $pinnedEmpty->planningState);
        self::assertFalse($pinnedEmpty->autoGenerated);

        $manualEmpty = new DayEntryRecord(
            dayOfWeek: 2,
            planningState: PlanningCellState::Manual,
        );
        self::assertSame(PlanningCellState::Auto, $manualEmpty->planningState);
        self::assertFalse($manualEmpty->autoGenerated);
    }
}
