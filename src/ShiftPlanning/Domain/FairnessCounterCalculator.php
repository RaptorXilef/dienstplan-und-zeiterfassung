<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Domain;

use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\SharedKernel\Domain\IsoWeek;

/**
 * Pure domain calculator for rolling historical Early (F) / Late (S) fairness baseline counts
 * and privacy-safe previous-week planned shift extraction.
 */
final readonly class FairnessCounterCalculator
{
    public const int ROLLING_WINDOW_WEEKS = 4;

    /**
     * Returns the 3 historical ISO weeks strictly preceding the displayed week: [W-3, W-2, W-1].
     *
     * @return list<IsoWeek>
     */
    public function historicalWeeksBefore(IsoWeek $targetWeek): array
    {
        $w1 = $targetWeek->previous();
        $w2 = $w1->previous();
        $w3 = $w2->previous();

        return [$w3, $w2, $w1];
    }

    public function buildWindowLabel(IsoWeek $targetWeek): string
    {
        $startWeek = $targetWeek->previous()->previous()->previous();
        if ($startWeek->year === $targetWeek->year) {
            return sprintf(
                'KW %02d-%02d (%d KW, inkl. Entwurf)',
                $startWeek->week,
                $targetWeek->week,
                self::ROLLING_WINDOW_WEEKS,
            );
        }

        return sprintf(
            'KW %02d/%d-KW %02d/%d (%d KW, inkl. Entwurf)',
            $startWeek->week,
            $startWeek->year,
            $targetWeek->week,
            $targetWeek->year,
            self::ROLLING_WINDOW_WEEKS,
        );
    }

    /**
     * Counts historical early (F) and late (S) shifts in the given prior week rows
     * (excluding the currently edited week so client-side live counts never double-count).
     *
     * @param list<?EmployeeWeekRecord> $historicalWeekRows
     *
     * @return array{early: int, late: int}
     */
    public function countHistoricalBase(
        array $historicalWeekRows,
        int $earlyStartMinutes,
        int $earlyEndMinutes,
        int $lateStartMinutes,
        int $lateEndMinutes,
        AbsenceCodeCatalog $absenceCatalog,
        bool $applyScheduleActualCorrections,
    ): array {
        $earlyCount = 0;
        $lateCount = 0;

        foreach ($historicalWeekRows as $weekRow) {
            if ($weekRow === null) {
                continue;
            }

            foreach ($weekRow->days as $dayEntry) {
                if (!$this->entryCountsForCoverage($dayEntry, $absenceCatalog)) {
                    continue;
                }

                $blocks = ($applyScheduleActualCorrections && $dayEntry->hasActualCorrection())
                    ? $dayEntry->allActualBlocks()
                    : $dayEntry->allPlannedBlocks();

                if ($blocks === []) {
                    continue;
                }

                $mergedIntervals = $this->mergeBlocksToIntervals($blocks);
                if ($this->intervalsCoverWindow($mergedIntervals, $earlyStartMinutes, $earlyEndMinutes)) {
                    ++$earlyCount;
                }
                if ($this->intervalsCoverWindow($mergedIntervals, $lateStartMinutes, $lateEndMinutes)) {
                    ++$lateCount;
                }
            }
        }

        return [
            'early' => $earlyCount,
            'late' => $lateCount,
        ];
    }

    /**
     * Extracts ONLY planned shift time blocks from a previous-week day entry for ghost hints / 1-click copy.
     * Strictly omits notes, absence codes, day events, flextime flags, and actual corrections (DSGVO).
     *
     * @return ?array{
     *     block1: array{start: string, end: string},
     *     block2: ?array{start: string, end: string},
     *     additionalBlocks: list<array{start: string, end: string}>,
     * }
     */
    public function extractPreviousWeekGhostShift(
        ?DayEntryRecord $entry,
        AbsenceCodeCatalog $absenceCatalog,
    ): ?array {
        if ($entry === null || $entry->block1 === null || $entry->isFlextimeDay) {
            return null;
        }

        if (
            $absenceCatalog->isTrueFullDayAbsence($entry->dayNote)
            || $absenceCatalog->reducesWeeklyWorkDays($entry->dayNote)
        ) {
            return null;
        }

        $block1 = $this->formatBlock($entry->block1);
        if ($block1 === null) {
            return null;
        }

        $block2 = $entry->block2 !== null ? $this->formatBlock($entry->block2) : null;
        $additional = [];
        foreach ($entry->additionalBlocks as $extraBlock) {
            $formatted = $this->formatBlock($extraBlock);
            if ($formatted !== null) {
                $additional[] = $formatted;
            }
        }

        return [
            'block1' => $block1,
            'block2' => $block2,
            'additionalBlocks' => $additional,
        ];
    }

    private function entryCountsForCoverage(DayEntryRecord $entry, AbsenceCodeCatalog $absenceCatalog): bool
    {
        if ($entry->isFlextimeDay) {
            return false;
        }

        if (
            $absenceCatalog->isTrueFullDayAbsence($entry->dayNote)
            || $absenceCatalog->reducesWeeklyWorkDays($entry->dayNote)
        ) {
            return false;
        }

        foreach ($entry->dayEvents as $event) {
            if ($event->startHour === null && $event->endHour === null && !$event->countsInGroupCoverage) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<ShiftBlockRecord> $blocks
     *
     * @return list<array{0: int, 1: int}>
     */
    private function mergeBlocksToIntervals(array $blocks): array
    {
        $intervals = [];
        foreach ($blocks as $block) {
            $start = ($block->startHour * 60) + $block->startMinute;
            $end = ($block->endHour * 60) + $block->endMinute;
            if ($end > $start) {
                $intervals[] = [$start, $end];
            }
        }

        if ($intervals === []) {
            return [];
        }

        usort($intervals, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        $merged = [$intervals[0]];
        $count = count($intervals);
        for ($i = 1; $i < $count; ++$i) {
            $lastIdx = count($merged) - 1;
            if ($intervals[$i][0] <= $merged[$lastIdx][1]) {
                $merged[$lastIdx][1] = max($merged[$lastIdx][1], $intervals[$i][1]);
            } else {
                $merged[] = $intervals[$i];
            }
        }

        return $merged;
    }

    /**
     * @param list<array{0: int, 1: int}> $mergedIntervals
     */
    private function intervalsCoverWindow(array $mergedIntervals, int $winStart, int $winEnd): bool
    {
        foreach ($mergedIntervals as [$start, $end]) {
            if ($start <= $winStart && $end >= $winEnd) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return ?array{start: string, end: string}
     */
    private function formatBlock(ShiftBlockRecord $block): ?array
    {
        $start = ($block->startHour * 60) + $block->startMinute;
        $end = ($block->endHour * 60) + $block->endMinute;
        if ($end <= $start) {
            return null;
        }

        return [
            'start' => sprintf('%02d:%02d', $block->startHour, $block->startMinute),
            'end' => sprintf('%02d:%02d', $block->endHour, $block->endMinute),
        ];
    }
}
