<?php

declare(strict_types=1);

namespace App\Automation\Domain;

use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffEmploymentResolver;
use App\Contracts\Workspace\StaffMemberRecord;
use App\ShiftPlanning\Domain\AbsenceCategory;
use App\ShiftPlanning\Domain\AbsenceCodeCatalog;

/**
 * Pure domain interval engine computing exact minute-level group and facility
 * coverage intervals for an employee on a given day, accounting for absences,
 * external workdays, non-group-coverage work notes (Homeoffice / MPA), and
 * structured DayEventRecords (subtraction and cross-group coverage transfer).
 */
final readonly class CoverageIntervalSplitter
{
    private const int MINUTES_PER_DAY = 1440;

    /** @var array<string, true> */
    private const array NON_GROUP_COVERAGE_WORK_NOTES = [
        'homeoffice' => true,
        'ho' => true,
        'mpa' => true,
        'mittelbare paed. arbeit' => true,
        'mittelbare paed arbeit' => true,
        'mittelbare paedagogische arbeit' => true,
    ];

    public function __construct(
        private AbsenceCodeCatalog $absenceCatalog = new AbsenceCodeCatalog(),
        private StaffEmploymentResolver $employmentResolver = new StaffEmploymentResolver(),
    ) {
    }

    public function isNonGroupCoverageWorkNote(?string $dayNote): bool
    {
        foreach ($this->absenceCatalog->splitTokens($dayNote) as $token) {
            $normalized = $this->absenceCatalog->normalize($token);
            if (isset(self::NON_GROUP_COVERAGE_WORK_NOTES[$normalized])) {
                return true;
            }
        }

        return false;
    }

    public function splitDay(
        StaffMemberRecord $staff,
        DayEntryRecord $dayEntry,
        ?\DateTimeImmutable $dayDate = null,
    ): DayCoverageIntervals {
        if (!$staff->isActive) {
            return new DayCoverageIntervals();
        }

        if ($dayDate !== null && !$this->employmentResolver->isEmployedAndActiveOnDate($staff, $dayDate)) {
            return new DayCoverageIntervals();
        }

        if ($this->employmentResolver->matchesExternalWorkDay($staff, $dayEntry->dayNote)) {
            return new DayCoverageIntervals();
        }

        if ($dayEntry->isFlextimeDay) {
            return new DayCoverageIntervals();
        }

        $hasTimedEvent = false;
        foreach ($dayEntry->dayEvents as $event) {
            if ($event->isTimed()) {
                $hasTimedEvent = true;
                break;
            }
        }

        if ($this->isNonGroupCoverageWorkNote($dayEntry->dayNote)) {
            if (!$hasTimedEvent) {
                return new DayCoverageIntervals();
            }
        } elseif ($this->isFullAbsence($dayEntry)) {
            return new DayCoverageIntervals();
        }

        $workingIntervals = $this->extractWorkingIntervals($dayEntry);
        if ($workingIntervals === []) {
            return new DayCoverageIntervals();
        }

        // Pass 1: Subtract all non-group-coverage events (e.g. MPA, Homeoffice, Elterngespraech, Dienstberatung)
        $eligibleIntervals = $workingIntervals;
        foreach ($dayEntry->dayEvents as $event) {
            if ($event->countsInGroupCoverage) {
                continue;
            }

            $cutStart = $event->startTotalMinutes() ?? 0;
            $cutEnd = $event->endTotalMinutes() ?? self::MINUTES_PER_DAY;
            $eligibleIntervals = $this->subtractInterval($eligibleIntervals, $cutStart, $cutEnd);
            if ($eligibleIntervals === []) {
                return new DayCoverageIntervals();
            }
        }

        // Pass 2: Assign to primary area and transfer cross-group Springen intervals
        $facilityIntervals = $eligibleIntervals;

        /** @var array<string, list<array{start: int, end: int}>> $areaIntervalsById */
        $areaIntervalsById = [];
        $primaryAreaKey = $staff->areaId?->toString();
        if ($primaryAreaKey !== null) {
            $areaIntervalsById[$primaryAreaKey] = $eligibleIntervals;
        }

        foreach ($dayEntry->dayEvents as $event) {
            if (!$event->countsInGroupCoverage || $event->targetAreaId === null) {
                continue;
            }

            $targetAreaKey = $event->targetAreaId->toString();
            if ($primaryAreaKey !== null && $primaryAreaKey === $targetAreaKey) {
                continue;
            }

            $eventStart = $event->startTotalMinutes() ?? 0;
            $eventEnd = $event->endTotalMinutes() ?? self::MINUTES_PER_DAY;
            $transferred = $this->intersectInterval($eligibleIntervals, $eventStart, $eventEnd);
            if ($transferred === []) {
                continue;
            }

            foreach ($areaIntervalsById as $existingAreaKey => $existingIntervals) {
                if ($existingAreaKey === $targetAreaKey) {
                    continue;
                }

                $remaining = $existingIntervals;
                foreach ($transferred as $piece) {
                    $remaining = $this->subtractInterval($remaining, $piece['start'], $piece['end']);
                }

                if ($remaining === []) {
                    unset($areaIntervalsById[$existingAreaKey]);
                } else {
                    $areaIntervalsById[$existingAreaKey] = $remaining;
                }
            }

            $existingTarget = $areaIntervalsById[$targetAreaKey] ?? [];
            $areaIntervalsById[$targetAreaKey] = $this->mergeIntervals([...$existingTarget, ...$transferred]);
        }

        return new DayCoverageIntervals(
            facilityIntervals: $facilityIntervals,
            areaIntervalsById: $areaIntervalsById,
        );
    }

    /**
     * @param list<array{start: int, end: int}> $intervals
     *
     * @return list<array{start: int, end: int}>
     */
    public function clipIntervals(array $intervals, int $windowStart, int $windowEnd): array
    {
        if ($windowEnd <= $windowStart || $intervals === []) {
            return [];
        }

        return $this->intersectInterval($intervals, $windowStart, $windowEnd);
    }

    private function isFullAbsence(DayEntryRecord $dayEntry): bool
    {
        $category = $this->absenceCatalog->classify($dayEntry->dayNote);
        if ($category === null) {
            return false;
        }

        return match ($category) {
            AbsenceCategory::FullPaid,
            AbsenceCategory::UnpaidNoTargetReduction,
            AbsenceCategory::NonWorkingDayTargetReduction => true,
            default => false,
        };
    }

    /**
     * @return list<array{start: int, end: int}>
     */
    private function extractWorkingIntervals(DayEntryRecord $dayEntry): array
    {
        $raw = [];
        foreach ($dayEntry->allPlannedBlocks() as $block) {
            $range = $this->blockToRange($block);
            if ($range !== null) {
                $raw[] = $range;
            }
        }

        return $this->mergeIntervals($raw);
    }

    /**
     * @return ?array{start: int, end: int}
     */
    private function blockToRange(?ShiftBlockRecord $block): ?array
    {
        if ($block === null) {
            return null;
        }

        $start = ($block->startHour * 60) + $block->startMinute;
        $end = ($block->endHour * 60) + $block->endMinute;
        if ($end <= $start) {
            return null;
        }

        return ['start' => $start, 'end' => $end];
    }

    /**
     * @param list<array{start: int, end: int}> $intervals
     *
     * @return list<array{start: int, end: int}>
     */
    private function subtractInterval(array $intervals, int $cutStart, int $cutEnd): array
    {
        if ($cutEnd <= $cutStart || $intervals === []) {
            return $intervals;
        }

        $remaining = [];
        foreach ($intervals as $interval) {
            if ($interval['end'] <= $cutStart || $interval['start'] >= $cutEnd) {
                $remaining[] = $interval;
                continue;
            }

            if ($interval['start'] < $cutStart) {
                $remaining[] = ['start' => $interval['start'], 'end' => $cutStart];
            }

            if ($interval['end'] > $cutEnd) {
                $remaining[] = ['start' => $cutEnd, 'end' => $interval['end']];
            }
        }

        return $remaining;
    }

    /**
     * @param list<array{start: int, end: int}> $intervals
     *
     * @return list<array{start: int, end: int}>
     */
    private function intersectInterval(array $intervals, int $windowStart, int $windowEnd): array
    {
        if ($windowEnd <= $windowStart || $intervals === []) {
            return [];
        }

        $result = [];
        foreach ($intervals as $interval) {
            $start = max($interval['start'], $windowStart);
            $end = min($interval['end'], $windowEnd);
            if ($end > $start) {
                $result[] = ['start' => $start, 'end' => $end];
            }
        }

        return $result;
    }

    /**
     * @param list<array{start: int, end: int}> $intervals
     *
     * @return list<array{start: int, end: int}>
     */
    private function mergeIntervals(array $intervals): array
    {
        if (count($intervals) <= 1) {
            return $intervals;
        }

        usort(
            $intervals,
            static fn (array $left, array $right): int => [$left['start'], $left['end']] <=> [$right['start'], $right['end']],
        );

        $merged = [$intervals[0]];
        $count = count($intervals);
        for ($i = 1; $i < $count; ++$i) {
            $current = $intervals[$i];
            $lastIndex = count($merged) - 1;
            if ($current['start'] <= $merged[$lastIndex]['end']) {
                $merged[$lastIndex]['end'] = max($merged[$lastIndex]['end'], $current['end']);
            } else {
                $merged[] = $current;
            }
        }

        return $merged;
    }
}
