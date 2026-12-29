<?php

declare(strict_types=1);

namespace App\Automation\Application\AutoSchedule;

use App\Automation\Application\AutomationAccessPolicy;
use App\Automation\Domain\ApplyConflictMode;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Reporting\TimesheetSignatureChangeNotifierInterface;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\PlanningCellState;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ScopedWorkspaceWriterInterface;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceNotLoadedException;
use App\SharedKernel\Domain\IsoWeek;
use App\SharedKernel\Domain\StaffId;
use App\ShiftPlanning\Domain\AbsenceCategory;
use App\ShiftPlanning\Domain\AbsenceCodeCatalog;

final readonly class AdoptAutoScheduleDraftHandler
{
    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private PlanningWorkspaceRepositoryInterface $workspaceRepository,
        private AutoScheduleDraftStoreInterface $draftStore,
        private AutomationAccessPolicy $accessPolicy = new AutomationAccessPolicy(),
        private AbsenceCodeCatalog $absenceCatalog = new AbsenceCodeCatalog(),
        private ?TimesheetSignatureChangeNotifierInterface $signatureChangeNotifier = null,
        private ?ScopedWorkspaceWriterInterface $scopedWorkspaceWriter = null,
    ) {
    }

    public function handle(AdoptAutoScheduleDraftCommand $command): AdoptedAutoScheduleResult
    {
        $facility = $this->facilityDirectory->findSummaryById($command->facilityId);
        if ($facility === null) {
            throw new \InvalidArgumentException(sprintf('Einrichtung "%s" wurde nicht gefunden.', $command->facilityId->toString()));
        }

        $snapshot = $this->workspaceRepository->load($facility->id, $facility->planningYear);
        if ($snapshot === null) {
            throw WorkspaceNotLoadedException::forFacilityYear($facility->id, $facility->planningYear);
        }

        $draft = $this->draftStore->load($facility->id, $facility->planningYear, $command->draftId);
        if ($draft === null) {
            throw new \InvalidArgumentException('Auto-Planer-Entwurf wurde nicht gefunden oder ist abgelaufen.');
        }

        /** @var array<string, StaffMemberRecord> $staffById */
        $staffById = [];
        foreach ($snapshot->staffMembers as $member) {
            $staffById[$member->id->toString()] = $member;
        }

        /** @var array<int, WeekScheduleRecord> $existingWeeksByNumber */
        $existingWeeksByNumber = [];
        foreach ($snapshot->weeks as $existingWeek) {
            $existingWeeksByNumber[$existingWeek->weekNumber] = $existingWeek;
        }

        /** @var array<string, array{staffId: StaffId, year: int, month: int}> $changedMonths */
        $changedMonths = [];
        /** @var list<WeekScheduleRecord> $modifiedDraftWeeks */
        $modifiedDraftWeeks = [];

        // Re-verify area scope during adopt so out-of-scope rows in existing workspace can never be overwritten
        foreach ($draft->weeks as $draftWeek) {
            $currentWeek = $existingWeeksByNumber[$draftWeek->weekNumber] ?? new WeekScheduleRecord($draftWeek->weekNumber);
            $isoWeek = new IsoWeek($facility->planningYear, $draftWeek->weekNumber);

            /** @var array<string, EmployeeWeekRecord> $mergedRows */
            $mergedRows = [];
            foreach ($currentWeek->employeeRows as $existingRow) {
                $mergedRows[$existingRow->staffId->toString()] = $existingRow;
            }

            foreach ($draftWeek->employeeRows as $draftRow) {
                $staffKey = $draftRow->staffId->toString();
                $staff = $staffById[$staffKey] ?? null;
                if ($staff === null || !$this->accessPolicy->isStaffEditableByActor($command->actor, $staff)) {
                    continue;
                }

                $existingRow = $mergedRows[$staffKey] ?? null;
                if ($existingRow !== null) {
                    $mergedDays = [];
                    foreach ($draftRow->days as $dayOfWeek => $draftDay) {
                        $existingDay = $existingRow->days[$dayOfWeek] ?? null;
                        if ($existingDay !== null && $this->shouldKeepExistingDay($existingDay, $draft->conflictMode)) {
                            $mergedDays[$dayOfWeek] = $existingDay;
                        } else {
                            $mergedDays[$dayOfWeek] = $this->mergeFreshMetadataOntoDraftDay($draftDay, $existingDay);
                        }
                    }

                    foreach ($existingRow->days as $dayOfWeek => $existingDay) {
                        if (isset($mergedDays[$dayOfWeek])) {
                            continue;
                        }

                        if ($this->shouldKeepExistingDay($existingDay, $draft->conflictMode)) {
                            $mergedDays[$dayOfWeek] = $existingDay;
                        } elseif ($this->hasPreservedNonShiftMetadata($existingDay)) {
                            $mergedDays[$dayOfWeek] = new DayEntryRecord(
                                dayOfWeek: $dayOfWeek,
                                block1: null,
                                block2: null,
                                dayNote: $this->isProtectedAbsence($existingDay) ? $existingDay->dayNote : null,
                                manualBreakCorrectionMinutes: 0,
                                manualOvertimeCorrectionDecimal: $existingDay->manualOvertimeCorrectionDecimal,
                                manualOvertimeCorrectionMinutes: $existingDay->manualOvertimeCorrectionMinutes,
                                weeklyHoursOverride: $existingDay->weeklyHoursOverride,
                                timesheetRemarkOverride: $existingDay->timesheetRemarkOverride,
                                actualBlock1: $existingDay->actualBlock1,
                                actualBlock2: $existingDay->actualBlock2,
                                actualBreakCorrectionMinutes: $existingDay->actualBreakCorrectionMinutes,
                                actualCorrectionReason: $existingDay->actualCorrectionReason,
                                actualRecordedByDisplayName: $existingDay->actualRecordedByDisplayName,
                                dayEvents: $existingDay->dayEvents,
                                additionalBlocks: [],
                                actualAdditionalBlocks: $existingDay->actualAdditionalBlocks,
                                employeeTimesheetNote: $existingDay->employeeTimesheetNote,
                                autoGenerated: false,
                            );
                        }
                    }

                    ksort($mergedDays);

                    $mergedRow = new EmployeeWeekRecord(
                        staffId: $draftRow->staffId,
                        days: $mergedDays,
                        weeklyWorkDaysOverride: $existingRow->weeklyWorkDaysOverride ?? $draftRow->weeklyWorkDaysOverride,
                        extraRowVisible: $existingRow->extraRowVisible || $draftRow->extraRowVisible,
                    );
                } else {
                    $mergedRow = $draftRow;
                }

                $mergedRows[$staffKey] = $mergedRow;

                if ($this->signatureChangeNotifier !== null && serialize($existingRow) !== serialize($mergedRow)) {
                    for ($day = 1; $day <= 7; ++$day) {
                        $oldDay = $existingRow?->days[$day] ?? null;
                        $newDay = $mergedRow->days[$day] ?? null;
                        if (serialize($oldDay) === serialize($newDay)) {
                            continue;
                        }
                        $date = $isoWeek->weekday($day);
                        $y = (int) $date->format('Y');
                        $m = (int) $date->format('n');
                        $changedMonths[sprintf('%s:%04d-%02d', $staffKey, $y, $m)] = [
                            'staffId' => $draftRow->staffId,
                            'year' => $y,
                            'month' => $m,
                        ];
                    }
                }
            }

            $updatedWeek = $currentWeek->withDraftContent(
                facilityDayNotices: $currentWeek->facilityDayNotices,
                employeeRows: array_values($mergedRows),
            );
            $existingWeeksByNumber[$draftWeek->weekNumber] = $updatedWeek;
            $modifiedDraftWeeks[] = $updatedWeek;
        }

        $scopedWriter = $this->scopedWorkspaceWriter
            ?? ($this->workspaceRepository instanceof ScopedWorkspaceWriterInterface ? $this->workspaceRepository : null);
        if ($scopedWriter !== null) {
            $scopedWriter->saveWeeks($facility->id, $facility->planningYear, $modifiedDraftWeeks);
        } else {
            $this->workspaceRepository->save($snapshot->withWeeks(array_values($existingWeeksByNumber)));
        }
        $this->draftStore->delete($facility->id, $facility->planningYear, $command->draftId);

        if ($this->signatureChangeNotifier !== null) {
            foreach ($changedMonths as $entry) {
                $this->signatureChangeNotifier->notifyMonthDataChanged(
                    facilityId: $facility->id,
                    staffId: $entry['staffId'],
                    year: $entry['year'],
                    month: $entry['month'],
                    source: 'automation.adopt_auto_schedule_draft',
                    actor: $command->actor,
                    metadata: [
                        'from_week' => $draft->fromWeek,
                        'to_week' => $draft->toWeek,
                    ],
                );
            }
        }

        return new AdoptedAutoScheduleResult(
            planningYear: $facility->planningYear,
            fromWeek: $draft->fromWeek,
            toWeek: $draft->toWeek,
            assignedShifts: $draft->diagnostics->assignedShifts,
            preservedAbsences: $draft->diagnostics->preservedAbsences,
            preservedExistingShifts: $draft->diagnostics->preservedExistingShifts,
        );
    }

    private function shouldKeepExistingDay(DayEntryRecord $existingDay, ApplyConflictMode $conflictMode): bool
    {
        if ($existingDay->planningState === PlanningCellState::Pinned) {
            return true;
        }

        if ($this->isProtectedAbsence($existingDay)) {
            return true;
        }

        return $conflictMode === ApplyConflictMode::PreserveAbsencesAndExisting && $this->isProtectedManualShift($existingDay);
    }

    private function mergeFreshMetadataOntoDraftDay(DayEntryRecord $draftDay, ?DayEntryRecord $existingDay): DayEntryRecord
    {
        if ($existingDay === null) {
            return $draftDay;
        }

        return new DayEntryRecord(
            dayOfWeek: $draftDay->dayOfWeek,
            block1: $draftDay->block1,
            block2: $draftDay->block2,
            dayNote: $draftDay->dayNote,
            manualBreakCorrectionMinutes: $draftDay->manualBreakCorrectionMinutes,
            manualOvertimeCorrectionDecimal: $existingDay->manualOvertimeCorrectionDecimal !== 0.0
                ? $existingDay->manualOvertimeCorrectionDecimal
                : $draftDay->manualOvertimeCorrectionDecimal,
            manualOvertimeCorrectionMinutes: $existingDay->manualOvertimeCorrectionMinutes !== 0
                ? $existingDay->manualOvertimeCorrectionMinutes
                : $draftDay->manualOvertimeCorrectionMinutes,
            weeklyHoursOverride: $existingDay->weeklyHoursOverride ?? $draftDay->weeklyHoursOverride,
            timesheetRemarkOverride: $existingDay->timesheetRemarkOverride ?? $draftDay->timesheetRemarkOverride,
            actualBlock1: $existingDay->actualBlock1 ?? $draftDay->actualBlock1,
            actualBlock2: $existingDay->actualBlock2 ?? $draftDay->actualBlock2,
            actualBreakCorrectionMinutes: $existingDay->actualBreakCorrectionMinutes ?? $draftDay->actualBreakCorrectionMinutes,
            actualCorrectionReason: $existingDay->actualCorrectionReason ?? $draftDay->actualCorrectionReason,
            actualRecordedByDisplayName: $existingDay->actualRecordedByDisplayName ?? $draftDay->actualRecordedByDisplayName,
            dayEvents: $existingDay->dayEvents !== [] ? $existingDay->dayEvents : $draftDay->dayEvents,
            additionalBlocks: $draftDay->additionalBlocks,
            actualAdditionalBlocks: $existingDay->actualAdditionalBlocks !== []
                ? $existingDay->actualAdditionalBlocks
                : $draftDay->actualAdditionalBlocks,
            employeeTimesheetNote: $existingDay->employeeTimesheetNote ?? $draftDay->employeeTimesheetNote,
            autoGenerated: $draftDay->autoGenerated,
            isFlextimeDay: $draftDay->isFlextimeDay,
            flextimeLabel: $draftDay->flextimeLabel,
            planningState: $draftDay->planningState,
        );
    }

    private function isProtectedAbsence(DayEntryRecord $entry): bool
    {
        if ($entry->dayNote === null) {
            return false;
        }

        foreach ($this->absenceCatalog->splitTokens($entry->dayNote) as $token) {
            if (str_starts_with($this->absenceCatalog->normalize($token), 'mehrzeit ')) {
                return true;
            }
        }

        $category = $this->absenceCatalog->classify($entry->dayNote);
        if ($category === null) {
            return false;
        }

        return match ($category) {
            AbsenceCategory::FullPaid,
            AbsenceCategory::PartialQuarter,
            AbsenceCategory::PartialHalf,
            AbsenceCategory::PartialThreeQuarters,
            AbsenceCategory::NonWorkingDayTargetReduction,
            AbsenceCategory::UnpaidNoTargetReduction => true,
            AbsenceCategory::InfoOnly,
            AbsenceCategory::NoBreakOverride => false,
        };
    }

    private function hasPreservedNonShiftMetadata(DayEntryRecord $entry): bool
    {
        return $entry->dayEvents !== []
            || $entry->actualBlock1 !== null
            || $entry->actualBlock2 !== null
            || $entry->actualAdditionalBlocks !== []
            || $entry->employeeTimesheetNote !== null
            || $entry->timesheetRemarkOverride !== null
            || $entry->manualOvertimeCorrectionDecimal !== 0.0
            || $entry->manualOvertimeCorrectionMinutes !== 0
            || $entry->weeklyHoursOverride !== null;
    }

    private function isProtectedManualShift(DayEntryRecord $entry): bool
    {
        if (!$entry->planningState->isProtectedFromAutoSchedule()) {
            return false;
        }

        return $entry->hasPlannedContent();
    }
}
