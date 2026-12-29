<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Application\ChangeProposal;

use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\PublishedWeekSnapshot;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\SharedKernel\Domain\IsoWeek;
use App\SharedKernel\Domain\StaffId;
use App\ShiftPlanning\Domain\AbsenceCategory;
use App\ShiftPlanning\Domain\AbsenceCodeCatalog;
use App\ShiftPlanning\Domain\ChangeProposal\ShiftChangeProposalType;

/**
 * Pure helper applying an approved shift swap, sick-leave coverage, or shift extension
 * to a WorkspaceSnapshot for the target date.
 *
 * For SickCoverage and ShiftExtension, the covered sick colleague's schedule entry
 * (including their sick note) is never touched.
 */
final readonly class ShiftChangeApplier
{
    public function __construct(
        private AbsenceCodeCatalog $absenceCatalog = new AbsenceCodeCatalog(),
    ) {
    }

    public function apply(
        WorkspaceSnapshot $snapshot,
        ShiftChangeProposalType $type,
        \DateTimeImmutable $workDate,
        StaffId $initiatorStaffId,
        ?StaffId $partnerStaffId,
        ShiftBlockRecord $initiatorBlock1,
        ?ShiftBlockRecord $initiatorBlock2 = null,
        ?ShiftBlockRecord $partnerBlock1 = null,
        ?ShiftBlockRecord $partnerBlock2 = null,
        ?\DateTimeImmutable $partnerWorkDate = null,
    ): WorkspaceSnapshot {
        $updated = $this->applySingleStaffUpdate(
            snapshot: $snapshot,
            workDate: $workDate,
            staffId: $initiatorStaffId,
            block1: $initiatorBlock1,
            block2: $initiatorBlock2,
        );

        // Only for ShiftSwap: also update partner's shift times on partner's target day (defaults to $workDate)
        if ($type === ShiftChangeProposalType::ShiftSwap) {
            if ($partnerStaffId === null || $partnerBlock1 === null) {
                throw new \InvalidArgumentException('Ein Diensttausch benoetigt Tauschpartner und dessen neue Dienstzeiten.');
            }

            $updated = $this->applySingleStaffUpdate(
                snapshot: $updated,
                workDate: $partnerWorkDate ?? $workDate,
                staffId: $partnerStaffId,
                block1: $partnerBlock1,
                block2: $partnerBlock2,
            );
        }

        return $updated;
    }

    public function applySingle(
        WorkspaceSnapshot $snapshot,
        \DateTimeImmutable $workDate,
        StaffId $staffId,
        ShiftBlockRecord $block1,
        ?ShiftBlockRecord $block2 = null,
    ): WorkspaceSnapshot {
        return $this->applySingleStaffUpdate(
            snapshot: $snapshot,
            workDate: $workDate,
            staffId: $staffId,
            block1: $block1,
            block2: $block2,
        );
    }

    private function applySingleStaffUpdate(
        WorkspaceSnapshot $snapshot,
        \DateTimeImmutable $workDate,
        StaffId $staffId,
        ShiftBlockRecord $block1,
        ?ShiftBlockRecord $block2,
    ): WorkspaceSnapshot {
        $isoWeek = IsoWeek::fromDate($workDate);
        if ($isoWeek->year !== $snapshot->planningYear) {
            throw new \InvalidArgumentException(sprintf('Das Datum %s liegt in Planungsjahr %d (erwartet %d).', $workDate->format('d.m.Y'), $isoWeek->year, $snapshot->planningYear));
        }

        $dayOfWeek = (int) $workDate->format('N');
        if ($dayOfWeek > 5) {
            throw new \InvalidArgumentException('Dienstplan-Aenderungen sind nur fuer Werktage (Mo-Fr) moeglich.');
        }

        $targetWeekNumber = $isoWeek->week;
        $existingWeek = null;
        $otherWeeks = [];
        foreach ($snapshot->weeks as $week) {
            if ($week->weekNumber === $targetWeekNumber) {
                $existingWeek = $week;
            } else {
                $otherWeeks[] = $week;
            }
        }

        /** @var array<string, EmployeeWeekRecord> $rowsByStaffId */
        $rowsByStaffId = [];
        if ($existingWeek !== null) {
            foreach ($existingWeek->employeeRows as $row) {
                $rowsByStaffId[$row->staffId->toString()] = $row;
            }
        }

        $staffKey = $staffId->toString();
        $rowsByStaffId[$staffKey] = $this->replaceStaffDayBlocks(
            existingRow: $rowsByStaffId[$staffKey] ?? null,
            staffId: $staffId,
            dayOfWeek: $dayOfWeek,
            block1: $block1,
            block2: $block2,
        );

        $updatedPublishedSnapshot = $existingWeek?->publishedSnapshot;
        if ($existingWeek !== null && $existingWeek->isPublished() && $existingWeek->publishedSnapshot !== null) {
            /** @var array<string, EmployeeWeekRecord> $publishedRowsByStaffId */
            $publishedRowsByStaffId = [];
            foreach ($existingWeek->publishedSnapshot->employeeRows as $pubRow) {
                $publishedRowsByStaffId[$pubRow->staffId->toString()] = $pubRow;
            }
            $publishedRowsByStaffId[$staffKey] = $this->replaceStaffDayBlocks(
                existingRow: $publishedRowsByStaffId[$staffKey] ?? null,
                staffId: $staffId,
                dayOfWeek: $dayOfWeek,
                block1: $block1,
                block2: $block2,
            );
            $updatedPublishedSnapshot = new PublishedWeekSnapshot(
                facilityDayNotices: $existingWeek->publishedSnapshot->facilityDayNotices,
                employeeRows: array_values($publishedRowsByStaffId),
            );
        }

        $updatedWeeks = $otherWeeks;
        $updatedWeeks[] = new WeekScheduleRecord(
            weekNumber: $targetWeekNumber,
            facilityDayNotices: $existingWeek->facilityDayNotices ?? [],
            employeeRows: array_values($rowsByStaffId),
            publishedAt: $existingWeek?->publishedAt,
            publishedByUserId: $existingWeek?->publishedByUserId,
            publishedSnapshot: $updatedPublishedSnapshot,
        );

        return $snapshot->withWeeks($updatedWeeks);
    }

    private function replaceStaffDayBlocks(
        ?EmployeeWeekRecord $existingRow,
        StaffId $staffId,
        int $dayOfWeek,
        ShiftBlockRecord $block1,
        ?ShiftBlockRecord $block2,
    ): EmployeeWeekRecord {
        $days = $existingRow->days ?? [];
        $existingDay = $days[$dayOfWeek] ?? null;

        $preservedNote = $existingDay?->dayNote;
        if ($preservedNote !== null) {
            $category = $this->absenceCatalog->classify($preservedNote);
            if (
                $this->absenceCatalog->isSickLeaveNote($preservedNote)
                || in_array($category, [AbsenceCategory::FullPaid, AbsenceCategory::UnpaidNoTargetReduction, AbsenceCategory::NonWorkingDayTargetReduction], true)
            ) {
                throw new \InvalidArgumentException(sprintf('Am ausgewaehlten Tag liegt bereits eine aktive Abwesenheit/Krankmeldung ("%s") vor und darf nicht durch eine Schichtaenderung ueberschrieben werden.', $preservedNote));
            }
        }

        $days[$dayOfWeek] = new DayEntryRecord(
            dayOfWeek: $dayOfWeek,
            block1: $block1,
            block2: $block2,
            dayNote: $preservedNote,
            manualBreakCorrectionMinutes: $existingDay->manualBreakCorrectionMinutes ?? 0,
            manualOvertimeCorrectionDecimal: $existingDay->manualOvertimeCorrectionDecimal ?? 0.0,
            manualOvertimeCorrectionMinutes: $existingDay->manualOvertimeCorrectionMinutes ?? 0,
            weeklyHoursOverride: $existingDay?->weeklyHoursOverride,
            timesheetRemarkOverride: $existingDay?->timesheetRemarkOverride,
            actualBlock1: $existingDay?->actualBlock1,
            actualBlock2: $existingDay?->actualBlock2,
            actualBreakCorrectionMinutes: $existingDay?->actualBreakCorrectionMinutes,
            actualCorrectionReason: $existingDay?->actualCorrectionReason,
            actualRecordedByDisplayName: $existingDay?->actualRecordedByDisplayName,
            dayEvents: $existingDay->dayEvents ?? [],
            additionalBlocks: $existingDay->additionalBlocks ?? [],
            actualAdditionalBlocks: $existingDay->actualAdditionalBlocks ?? [],
            employeeTimesheetNote: $existingDay?->employeeTimesheetNote,
            autoGenerated: false,
            isFlextimeDay: $existingDay->isFlextimeDay ?? false,
            flextimeLabel: $existingDay->flextimeLabel ?? '',
        );

        return new EmployeeWeekRecord(
            staffId: $staffId,
            days: $days,
            weeklyWorkDaysOverride: $existingRow?->weeklyWorkDaysOverride,
            extraRowVisible: $existingRow->extraRowVisible ?? false,
        );
    }
}
