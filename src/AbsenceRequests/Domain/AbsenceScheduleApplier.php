<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Domain;

use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\PublishedWeekSnapshot;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\TimeOfDay;
use App\SharedKernel\Domain\TimeRange;

/**
 * Pure domain service applying approved absence requests and sick-leave ranges onto a WorkspaceSnapshot.
 */
final readonly class AbsenceScheduleApplier
{
    /**
     * Applies a full-day absence (Urlaub, AZV, Regenerationstag, Mehrzeit, Krank, Krank mit Attest, Kindkrank, Karenztag)
     * across all provided workdays matching $snapshot->planningYear, clearing conflicting shift blocks.
     *
     * @param list<WorkdaySlot> $workdays
     */
    public function applyFullDayAbsence(
        WorkspaceSnapshot $snapshot,
        StaffId $staffId,
        array $workdays,
        string $canonicalDayNote,
    ): WorkspaceSnapshot {
        $slotsForYear = array_values(array_filter(
            $workdays,
            static fn (WorkdaySlot $slot): bool => $slot->isoYear === $snapshot->planningYear,
        ));

        if ($slotsForYear === []) {
            return $snapshot;
        }

        return $this->mutateDaysForStaff(
            snapshot: $snapshot,
            staffId: $staffId,
            slots: $slotsForYear,
            mutator: static fn (int $dayOfWeek, ?DayEntryRecord $existing): DayEntryRecord => new DayEntryRecord(
                dayOfWeek: $dayOfWeek,
                block1: null,
                block2: null,
                dayNote: $canonicalDayNote,
                manualBreakCorrectionMinutes: 0,
                manualOvertimeCorrectionDecimal: 0.0,
                manualOvertimeCorrectionMinutes: 0,
                weeklyHoursOverride: $existing?->weeklyHoursOverride,
                timesheetRemarkOverride: $existing?->timesheetRemarkOverride,
                actualBlock1: $existing?->actualBlock1,
                actualBlock2: $existing?->actualBlock2,
                actualBreakCorrectionMinutes: $existing?->actualBreakCorrectionMinutes,
                actualCorrectionReason: $existing?->actualCorrectionReason,
                actualRecordedByDisplayName: $existing?->actualRecordedByDisplayName,
                dayEvents: $existing->dayEvents ?? [],
                additionalBlocks: [],
                actualAdditionalBlocks: $existing->actualAdditionalBlocks ?? [],
                employeeTimesheetNote: $existing?->employeeTimesheetNote,
            ),
        );
    }

    /**
     * Applies an hourly overtime reduction window (e.g. 12:00-14:00) on all provided workdays matching $snapshot->planningYear.
     *
     * Behavior:
     * - Trims any overlapping shift block(s) cleanly so the employee's worked time decreases by the reduced window
     *   (which lowers weekly actual hours against contract target and thereby reduces overtime balance accurately).
     * - If the reduction window sits strictly inside a single shift block, splits that block around the window (when block2 is free).
     * - Records the day note as "Mehrzeit HH:MM-HH:MM" (preserving non-conflicting existing note suffix if helpful, or replacing empty/previous Mehrzeit note).
     * - AutoScheduleSolver explicitly treats "Mehrzeit HH:MM-HH:MM" as a protected absence so the trimmed day is never overwritten.
     *
     * @param list<WorkdaySlot> $workdays
     */
    public function applyHourlyOvertimeReduction(
        WorkspaceSnapshot $snapshot,
        StaffId $staffId,
        array $workdays,
        TimeRange $reductionWindow,
    ): WorkspaceSnapshot {
        if (!$reductionWindow->isValid()) {
            throw new \InvalidArgumentException('Der Zeitraum fuer den stundenweisen Mehrzeitabbau ist ungueltig.');
        }

        $slotsForYear = array_values(array_filter(
            $workdays,
            static fn (WorkdaySlot $slot): bool => $slot->isoYear === $snapshot->planningYear,
        ));

        if ($slotsForYear === []) {
            return $snapshot;
        }

        $note = sprintf('Mehrzeit %s-%s', $reductionWindow->start->format(), $reductionWindow->end->format());

        return $this->mutateDaysForStaff(
            snapshot: $snapshot,
            staffId: $staffId,
            slots: $slotsForYear,
            mutator: fn (int $dayOfWeek, ?DayEntryRecord $existing): DayEntryRecord => $this->applyHourlyReductionToDay(
                dayOfWeek: $dayOfWeek,
                existing: $existing,
                reductionWindow: $reductionWindow,
                note: $note,
            ),
        );
    }

    private function applyHourlyReductionToDay(
        int $dayOfWeek,
        ?DayEntryRecord $existing,
        TimeRange $reductionWindow,
        string $note,
    ): DayEntryRecord {
        $existingBlocks = [];
        if ($existing !== null) {
            foreach ($existing->allPlannedBlocks() as $plannedBlock) {
                $existingBlocks[] = $this->toTimeRange($plannedBlock);
            }
        }

        /** @var list<TimeRange> $trimmedRanges */
        $trimmedRanges = [];
        foreach ($existingBlocks as $block) {
            foreach ($this->subtractRange($block, $reductionWindow) as $piece) {
                $trimmedRanges[] = $piece;
            }
        }

        $newBlock1 = isset($trimmedRanges[0]) ? $this->toBlockRecord($trimmedRanges[0]) : null;
        $newBlock2 = isset($trimmedRanges[1]) ? $this->toBlockRecord($trimmedRanges[1]) : null;
        $newAdditionalBlocks = [];
        $trimmedCount = count($trimmedRanges);
        for ($i = 2; $i < $trimmedCount; ++$i) {
            $newAdditionalBlocks[] = $this->toBlockRecord($trimmedRanges[$i]);
        }

        return new DayEntryRecord(
            dayOfWeek: $dayOfWeek,
            block1: $newBlock1,
            block2: $newBlock2,
            dayNote: $note,
            manualBreakCorrectionMinutes: $existing->manualBreakCorrectionMinutes ?? 0,
            manualOvertimeCorrectionDecimal: $existing->manualOvertimeCorrectionDecimal ?? 0.0,
            manualOvertimeCorrectionMinutes: $existing->manualOvertimeCorrectionMinutes ?? 0,
            weeklyHoursOverride: $existing?->weeklyHoursOverride,
            timesheetRemarkOverride: $existing?->timesheetRemarkOverride,
            actualBlock1: $existing?->actualBlock1,
            actualBlock2: $existing?->actualBlock2,
            actualBreakCorrectionMinutes: $existing?->actualBreakCorrectionMinutes,
            actualCorrectionReason: $existing?->actualCorrectionReason,
            actualRecordedByDisplayName: $existing?->actualRecordedByDisplayName,
            dayEvents: $existing->dayEvents ?? [],
            additionalBlocks: $newAdditionalBlocks,
            actualAdditionalBlocks: $existing->actualAdditionalBlocks ?? [],
            employeeTimesheetNote: $existing?->employeeTimesheetNote,
        );
    }

    /**
     * Subtracts $cut from $block, returning 0, 1, or 2 remaining non-empty ranges.
     *
     * @return list<TimeRange>
     */
    private function subtractRange(TimeRange $block, TimeRange $cut): array
    {
        if (!$block->overlaps($cut)) {
            return [$block];
        }

        $remaining = [];
        if ($block->start->isBefore($cut->start)) {
            $remaining[] = new TimeRange($block->start, $cut->start);
        }

        if ($cut->end->isBefore($block->end)) {
            $remaining[] = new TimeRange($cut->end, $block->end);
        }

        return $remaining;
    }

    /**
     * @param list<WorkdaySlot>                             $slots
     * @param callable(int, ?DayEntryRecord):DayEntryRecord $mutator
     */
    private function mutateDaysForStaff(
        WorkspaceSnapshot $snapshot,
        StaffId $staffId,
        array $slots,
        callable $mutator,
    ): WorkspaceSnapshot {
        /** @var array<int, list<int>> $daysByWeek */
        $daysByWeek = [];
        foreach ($slots as $slot) {
            $daysByWeek[$slot->weekNumber][] = $slot->dayOfWeek;
        }

        /** @var array<int, WeekScheduleRecord> $weeksByNumber */
        $weeksByNumber = [];
        foreach ($snapshot->weeks as $week) {
            $weeksByNumber[$week->weekNumber] = $week;
        }

        foreach ($daysByWeek as $weekNumber => $weekdays) {
            $weekRecord = $weeksByNumber[$weekNumber] ?? new WeekScheduleRecord(
                weekNumber: $weekNumber,
                facilityDayNotices: [],
                employeeRows: [],
            );

            $rowsByStaff = [];
            foreach ($weekRecord->employeeRows as $row) {
                $rowsByStaff[$row->staffId->toString()] = $row;
            }

            $staffKey = $staffId->toString();
            $existingRow = $rowsByStaff[$staffKey] ?? new EmployeeWeekRecord(
                staffId: $staffId,
                days: [],
            );

            $days = $existingRow->days;
            foreach ($weekdays as $dayOfWeek) {
                $days[$dayOfWeek] = $mutator($dayOfWeek, $days[$dayOfWeek] ?? null);
            }
            ksort($days);

            $rowsByStaff[$staffKey] = new EmployeeWeekRecord(
                staffId: $staffId,
                days: $days,
                weeklyWorkDaysOverride: $existingRow->weeklyWorkDaysOverride,
                extraRowVisible: $existingRow->extraRowVisible,
            );

            $updatedPublishedSnapshot = $weekRecord->publishedSnapshot;
            if ($weekRecord->isPublished() && $weekRecord->publishedSnapshot !== null) {
                /** @var array<string, EmployeeWeekRecord> $pubRowsByStaff */
                $pubRowsByStaff = [];
                foreach ($weekRecord->publishedSnapshot->employeeRows as $pubRow) {
                    $pubRowsByStaff[$pubRow->staffId->toString()] = $pubRow;
                }
                $existingPubRow = $pubRowsByStaff[$staffKey] ?? new EmployeeWeekRecord(
                    staffId: $staffId,
                    days: [],
                );
                $pubDays = $existingPubRow->days;
                foreach ($weekdays as $dayOfWeek) {
                    $pubDays[$dayOfWeek] = $mutator($dayOfWeek, $pubDays[$dayOfWeek] ?? null);
                }
                ksort($pubDays);
                $pubRowsByStaff[$staffKey] = new EmployeeWeekRecord(
                    staffId: $staffId,
                    days: $pubDays,
                    weeklyWorkDaysOverride: $existingPubRow->weeklyWorkDaysOverride,
                    extraRowVisible: $existingPubRow->extraRowVisible,
                );
                $updatedPublishedSnapshot = new PublishedWeekSnapshot(
                    facilityDayNotices: $weekRecord->publishedSnapshot->facilityDayNotices,
                    employeeRows: array_values($pubRowsByStaff),
                );
            }

            $weeksByNumber[$weekNumber] = new WeekScheduleRecord(
                weekNumber: $weekNumber,
                facilityDayNotices: $weekRecord->facilityDayNotices,
                employeeRows: array_values($rowsByStaff),
                publishedAt: $weekRecord->publishedAt,
                publishedByUserId: $weekRecord->publishedByUserId,
                publishedSnapshot: $updatedPublishedSnapshot,
            );
        }

        ksort($weeksByNumber);

        return $snapshot->withWeeks(array_values($weeksByNumber));
    }

    private function toTimeRange(ShiftBlockRecord $record): TimeRange
    {
        return new TimeRange(
            start: new TimeOfDay($record->startHour, $record->startMinute),
            end: new TimeOfDay($record->endHour, $record->endMinute),
        );
    }

    private function toBlockRecord(TimeRange $range): ShiftBlockRecord
    {
        return new ShiftBlockRecord(
            startHour: $range->start->hour,
            startMinute: $range->start->minute,
            endHour: $range->end->hour,
            endMinute: $range->end->minute,
        );
    }
}
