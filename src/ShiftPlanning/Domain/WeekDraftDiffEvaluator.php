<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Domain;

use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\DayEventRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\PublishedWeekSnapshot;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\SharedKernel\Domain\StaffId;

/**
 * Pure domain evaluator comparing the working draft of an ISO week against its last published snapshot.
 */
final readonly class WeekDraftDiffEvaluator
{
    public function __construct(
        private EmployeeWeekChangeDetector $changeDetector = new EmployeeWeekChangeDetector(),
    ) {
    }

    /**
     * Evaluates publication status and cell-level diffs for a week.
     * When $publishedSnapshotOverride is omitted, uses $draftWeek?->publishedSnapshot.
     */
    public function evaluate(
        ?WeekScheduleRecord $draftWeek,
        ?PublishedWeekSnapshot $publishedSnapshotOverride = null,
        bool $usePublishedOverride = false,
    ): WeekDraftDiffResult {
        $publishedSnapshot = $usePublishedOverride
            ? $publishedSnapshotOverride
            : ($draftWeek !== null && $draftWeek->isPublished() ? $draftWeek->publishedSnapshot : null);

        $draftNotices = $draftWeek->facilityDayNotices ?? [];
        $draftRowsByStaff = $this->indexRows($draftWeek->employeeRows ?? []);

        if ($publishedSnapshot === null) {
            /** @var array<int, true> $draftNoticeDays */
            $draftNoticeDays = [];
            for ($day = 1; $day <= 7; ++$day) {
                if ($this->normalizeText($draftNotices[$day] ?? null) !== null) {
                    $draftNoticeDays[$day] = true;
                }
            }

            /** @var array<string, array<int, WeekCellDiffKind>> $draftCells */
            $draftCells = [];
            /** @var list<string> $affectedStaff */
            $affectedStaff = [];
            foreach ($draftRowsByStaff as $staffId => $row) {
                for ($day = 1; $day <= 7; ++$day) {
                    $entry = $row->days[$day] ?? null;
                    if ($this->hasVisibleScheduleContent($entry)) {
                        $draftCells[$staffId][$day] = WeekCellDiffKind::Draft;
                    }
                }
                if (isset($draftCells[$staffId])) {
                    $affectedStaff[] = $staffId;
                }
            }

            if ($draftNoticeDays === [] && $draftCells === []) {
                return new WeekDraftDiffResult(WeekPublicationStatus::Empty);
            }

            sort($affectedStaff);

            return new WeekDraftDiffResult(
                status: WeekPublicationStatus::Draft,
                changedCellsByStaffAndDay: $draftCells,
                changedNoticeDays: $draftNoticeDays,
                affectedStaffIds: $affectedStaff,
            );
        }

        $publishedNotices = $publishedSnapshot->facilityDayNotices;
        $publishedRowsByStaff = $this->indexRows($publishedSnapshot->employeeRows);

        /** @var array<int, true> $changedNoticeDays */
        $changedNoticeDays = [];
        for ($day = 1; $day <= 7; ++$day) {
            $draftNotice = $this->normalizeText($draftNotices[$day] ?? null);
            $pubNotice = $this->normalizeText($publishedNotices[$day] ?? null);
            if ($draftNotice !== $pubNotice) {
                $changedNoticeDays[$day] = true;
            }
        }

        /** @var list<string> $allStaffIds */
        $allStaffIds = array_values(array_unique(array_merge(
            array_keys($draftRowsByStaff),
            array_keys($publishedRowsByStaff),
        )));
        sort($allStaffIds);

        /** @var array<string, array<int, WeekCellDiffKind>> $changedCells */
        $changedCells = [];
        /** @var list<string> $affectedStaff */
        $affectedStaff = [];

        foreach ($allStaffIds as $staffId) {
            $draftRow = $draftRowsByStaff[$staffId] ?? null;
            $pubRow = $publishedRowsByStaff[$staffId] ?? null;

            for ($day = 1; $day <= 7; ++$day) {
                $draftSig = $this->daySignature($draftRow?->days[$day] ?? null);
                $pubSig = $this->daySignature($pubRow?->days[$day] ?? null);
                if ($draftSig !== $pubSig) {
                    $changedCells[$staffId][$day] = WeekCellDiffKind::Changed;
                }
            }

            if (isset($changedCells[$staffId])) {
                $affectedStaff[] = $staffId;
            }
        }

        if ($changedNoticeDays === [] && $changedCells === []) {
            return new WeekDraftDiffResult(WeekPublicationStatus::Published);
        }

        return new WeekDraftDiffResult(
            status: WeekPublicationStatus::ModifiedAfterPublish,
            changedCellsByStaffAndDay: $changedCells,
            changedNoticeDays: $changedNoticeDays,
            affectedStaffIds: $affectedStaff,
        );
    }

    /**
     * Computes human-readable per-employee change summaries between a previous published snapshot
     * and the newly published week record (for diff-aware re-publish notifications).
     *
     * @return array<string, string> Map of staffId string => change summary
     */
    public function detectPerEmployeeChangeSummaries(
        PublishedWeekSnapshot $previousPublished,
        WeekScheduleRecord $newPublishedWeek,
    ): array {
        $previousRecord = $previousPublished->toWeekScheduleRecord($newPublishedWeek->weekNumber);

        /** @var array<string, StaffId> $allStaffIds */
        $allStaffIds = [];
        foreach ($previousRecord->employeeRows as $row) {
            $allStaffIds[$row->staffId->toString()] = $row->staffId;
        }
        foreach ($newPublishedWeek->employeeRows as $row) {
            $allStaffIds[$row->staffId->toString()] = $row->staffId;
        }

        /** @var array<string, string> $summaries */
        $summaries = [];
        foreach ($allStaffIds as $staffIdString => $staffId) {
            $summary = $this->changeDetector->detectChangeSummary($previousRecord, $newPublishedWeek, $staffId);
            if ($summary !== null) {
                $summaries[$staffIdString] = $summary;
            }
        }

        return $summaries;
    }

    /**
     * @param list<EmployeeWeekRecord> $rows
     *
     * @return array<string, EmployeeWeekRecord>
     */
    private function indexRows(array $rows): array
    {
        $indexed = [];
        foreach ($rows as $row) {
            $indexed[$row->staffId->toString()] = $row;
        }

        return $indexed;
    }

    private function hasVisibleScheduleContent(?DayEntryRecord $entry): bool
    {
        if ($entry === null) {
            return false;
        }

        if ($entry->allPlannedBlocks() !== []) {
            return true;
        }

        if ($this->normalizeText($entry->dayNote) !== null) {
            return true;
        }

        return $entry->dayEvents !== [];
    }

    private function daySignature(?DayEntryRecord $entry): string
    {
        if ($entry === null) {
            return '[]|null|[]';
        }

        $blocks = [];
        foreach ($entry->allPlannedBlocks() as $block) {
            $blocks[] = $this->formatBlock($block);
        }

        $note = $this->normalizeText($entry->dayNote);

        $events = [];
        foreach ($entry->dayEvents as $event) {
            $events[] = $this->eventSignature($event);
        }

        return implode(',', $blocks).'|'.($note ?? 'null').'|'.implode(';', $events);
    }

    private function formatBlock(ShiftBlockRecord $block): string
    {
        return sprintf(
            '%02d:%02d-%02d:%02d',
            $block->startHour,
            $block->startMinute,
            $block->endHour,
            $block->endMinute,
        );
    }

    private function eventSignature(DayEventRecord $event): string
    {
        $timeRange = $event->timeRangeFormatted() ?? '';
        $title = $this->normalizeText($event->title) ?? '';
        $note = $this->normalizeText($event->note) ?? '';
        $targetArea = $event->targetAreaId?->toString() ?? '';

        return strtolower($event->code).'|'.$title.'|'.$timeRange.'|'.$targetArea.'|'.($event->countsInGroupCoverage ? '1' : '0').'|'.$note;
    }

    private function normalizeText(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $collapsed = preg_replace('/\s+/', ' ', trim($value)) ?? trim($value);

        return $collapsed === '' ? null : $collapsed;
    }
}
