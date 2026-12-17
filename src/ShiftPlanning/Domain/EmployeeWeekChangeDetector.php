<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Domain;

use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\DayEventRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\SharedKernel\Domain\StaffId;

final readonly class EmployeeWeekChangeDetector
{
    private const array DAY_LABELS = [
        1 => 'Mo',
        2 => 'Di',
        3 => 'Mi',
        4 => 'Do',
        5 => 'Fr',
        6 => 'Sa',
        7 => 'So',
    ];

    public function detectChangeSummary(
        ?WeekScheduleRecord $previousWeek,
        WeekScheduleRecord $updatedWeek,
        StaffId $staffId,
    ): ?string {
        $oldRow = $previousWeek !== null ? $this->findEmployeeRow($previousWeek, $staffId) : null;
        $newRow = $this->findEmployeeRow($updatedWeek, $staffId);

        $changes = [];

        for ($day = 1; $day <= 7; ++$day) {
            $oldEntry = $oldRow?->days[$day] ?? null;
            $newEntry = $newRow?->days[$day] ?? null;

            $oldSignature = $this->daySignature($oldEntry);
            $newSignature = $this->daySignature($newEntry);

            if ($oldSignature === $newSignature) {
                continue;
            }

            $oldLabel = $this->formatDayState($oldEntry);
            $newLabel = $this->formatDayState($newEntry);
            $changes[] = sprintf('%s: %s -> %s', self::DAY_LABELS[$day], $oldLabel, $newLabel);
        }

        if ($changes === []) {
            return null;
        }

        return implode('; ', $changes);
    }

    private function findEmployeeRow(WeekScheduleRecord $week, StaffId $staffId): ?EmployeeWeekRecord
    {
        foreach ($week->employeeRows as $row) {
            if ($row->staffId->equals($staffId)) {
                return $row;
            }
        }

        return null;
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

    private function formatDayState(?DayEntryRecord $entry): string
    {
        if ($entry === null) {
            return 'Frei';
        }

        $parts = [];

        $blocks = [];
        foreach ($entry->allPlannedBlocks() as $block) {
            $blocks[] = $this->formatBlock($block);
        }
        if ($blocks !== []) {
            $parts[] = implode(', ', $blocks);
        }

        $note = $this->normalizeText($entry->dayNote);
        if ($note !== null) {
            $parts[] = $note;
        }

        $eventLabels = [];
        foreach ($entry->dayEvents as $event) {
            $eventLabels[] = $this->formatEvent($event);
        }
        if ($eventLabels !== []) {
            $parts[] = implode(', ', $eventLabels);
        }

        if ($parts === []) {
            return 'Frei';
        }

        return implode(' / ', $parts);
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

        return strtolower($event->code).'|'.$title.'|'.$timeRange.'|'.$note;
    }

    private function formatEvent(DayEventRecord $event): string
    {
        $timeRange = $event->timeRangeFormatted();
        if ($timeRange !== null) {
            return sprintf('%s (%s)', $event->title, $timeRange);
        }

        return $event->title;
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
