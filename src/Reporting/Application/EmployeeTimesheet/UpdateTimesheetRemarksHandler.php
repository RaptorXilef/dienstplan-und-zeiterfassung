<?php

declare(strict_types=1);

namespace App\Reporting\Application\EmployeeTimesheet;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Reporting\TimesheetSignatureChangeNotifierInterface;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\PlanningCellState;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\PublishedWeekSnapshot;
use App\Contracts\Workspace\ScopedWorkspaceWriterInterface;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceNotLoadedException;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\Reporting\Application\ReportingAccessDeniedException;
use App\Reporting\Application\ReportingFacilityNotFoundException;
use App\Reporting\Application\ReportingStaffNotFoundException;
use App\Reporting\Application\Security\ReportingAccessPolicy;
use App\SharedKernel\Domain\IsoWeek;

final readonly class UpdateTimesheetRemarksHandler
{
    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private PlanningWorkspaceRepositoryInterface $workspaceRepository,
        private ReportingAccessPolicy $accessPolicy = new ReportingAccessPolicy(),
        private ?TimesheetSignatureChangeNotifierInterface $signatureChangeNotifier = null,
        private ?ScopedWorkspaceWriterInterface $scopedWorkspaceWriter = null,
    ) {
    }

    public function handle(UpdateTimesheetRemarksCommand $command): void
    {
        $facility = $this->facilityDirectory->findSummaryById($command->facilityId);
        if (!$this->accessPolicy->canEditTimesheetRemarks($command->actor, $command->facilityId, $facility?->carrierId)) {
            throw new ReportingAccessDeniedException('Keine Berechtigung zum Bearbeiten von Zeiterfassungs-Bemerkungen.');
        }

        if ($facility === null) {
            throw ReportingFacilityNotFoundException::forId($command->facilityId);
        }

        $snapshot = $this->workspaceRepository->load($command->facilityId, $command->year);
        if ($snapshot === null) {
            throw WorkspaceNotLoadedException::forFacilityYear($command->facilityId, $command->year);
        }

        $staffExists = false;
        foreach ($snapshot->staffMembers as $member) {
            if ($member->id->equals($command->staffId)) {
                $staffExists = true;
                break;
            }
        }

        if (!$staffExists) {
            throw ReportingStaffNotFoundException::forId($command->staffId);
        }

        /** @var array<int, WorkspaceSnapshot> $snapshotsByIsoYear */
        $snapshotsByIsoYear = [$command->year => $snapshot];
        /** @var array<int, array<int, WeekScheduleRecord>> $weeksByIsoYearAndNumber */
        $weeksByIsoYearAndNumber = [$command->year => []];
        foreach ($snapshot->weeks as $weekRecord) {
            $weeksByIsoYearAndNumber[$command->year][$weekRecord->weekNumber] = $weekRecord;
        }
        /** @var array<int, array<int, true>> $dirtyWeeksByIsoYear */
        $dirtyWeeksByIsoYear = [];
        $anyRemarkChanged = false;

        $monthPrefix = sprintf('%04d-%02d-', $command->year, $command->month);
        $staffIdString = $command->staffId->toString();

        foreach ($command->remarksByIsoDate as $isoDate => $rawRemark) {
            if (!str_starts_with($isoDate, $monthPrefix)) {
                continue;
            }

            $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $isoDate, new \DateTimeZone('UTC'));
            if ($date === false || $date->format('Y-m-d') !== $isoDate) {
                continue;
            }

            $dayOfWeek = (int) $date->format('N');
            $isoWeek = IsoWeek::fromDate($date);
            $targetYear = $isoWeek->year;

            if (!isset($snapshotsByIsoYear[$targetYear])) {
                $adjacentSnapshot = $this->workspaceRepository->load($command->facilityId, $targetYear);
                if ($adjacentSnapshot === null) {
                    continue;
                }
                $snapshotsByIsoYear[$targetYear] = $adjacentSnapshot;
                $weeksByIsoYearAndNumber[$targetYear] = [];
                foreach ($adjacentSnapshot->weeks as $adjWeek) {
                    $weeksByIsoYearAndNumber[$targetYear][$adjWeek->weekNumber] = $adjWeek;
                }
            }

            $trimmedOverride = trim($rawRemark);
            $overrideValue = $trimmedOverride === '' ? null : mb_substr($trimmedOverride, 0, 255);

            $weekRecord = $weeksByIsoYearAndNumber[$targetYear][$isoWeek->week] ?? new WeekScheduleRecord(
                weekNumber: $isoWeek->week,
                facilityDayNotices: [],
                employeeRows: [],
            );

            /** @var array<string, EmployeeWeekRecord> $rowsByStaffId */
            $rowsByStaffId = [];
            foreach ($weekRecord->employeeRows as $row) {
                $rowsByStaffId[$row->staffId->toString()] = $row;
            }

            $existingRow = $rowsByStaffId[$staffIdString] ?? null;
            $days = $existingRow !== null ? $existingRow->days : [];
            $existingDay = $days[$dayOfWeek] ?? null;

            if ($existingDay === null && $overrideValue === null) {
                continue;
            }

            if ($existingDay?->timesheetRemarkOverride !== $overrideValue) {
                $anyRemarkChanged = true;
            }

            $updatedDay = new DayEntryRecord(
                dayOfWeek: $dayOfWeek,
                block1: $existingDay?->block1,
                block2: $existingDay?->block2,
                dayNote: $existingDay?->dayNote,
                manualBreakCorrectionMinutes: $existingDay->manualBreakCorrectionMinutes ?? 0,
                manualOvertimeCorrectionDecimal: $existingDay->manualOvertimeCorrectionDecimal ?? 0.0,
                manualOvertimeCorrectionMinutes: $existingDay->manualOvertimeCorrectionMinutes ?? 0,
                weeklyHoursOverride: $existingDay?->weeklyHoursOverride,
                timesheetRemarkOverride: $overrideValue,
                actualBlock1: $existingDay?->actualBlock1,
                actualBlock2: $existingDay?->actualBlock2,
                actualBreakCorrectionMinutes: $existingDay?->actualBreakCorrectionMinutes,
                actualCorrectionReason: $existingDay?->actualCorrectionReason,
                actualRecordedByDisplayName: $existingDay?->actualRecordedByDisplayName,
                dayEvents: $existingDay->dayEvents ?? [],
                additionalBlocks: $existingDay->additionalBlocks ?? [],
                actualAdditionalBlocks: $existingDay->actualAdditionalBlocks ?? [],
                employeeTimesheetNote: $existingDay?->employeeTimesheetNote,
                autoGenerated: $existingDay->autoGenerated ?? false,
                isFlextimeDay: $existingDay->isFlextimeDay ?? false,
                flextimeLabel: $existingDay->flextimeLabel ?? '',
                planningState: $existingDay->planningState ?? PlanningCellState::Manual,
            );

            $isEmptyDay = $updatedDay->block1 === null
                && $updatedDay->block2 === null
                && $updatedDay->additionalBlocks === []
                && $updatedDay->actualBlock1 === null
                && $updatedDay->actualBlock2 === null
                && $updatedDay->actualAdditionalBlocks === []
                && $updatedDay->dayNote === null
                && $updatedDay->manualBreakCorrectionMinutes === 0
                && $updatedDay->manualOvertimeCorrectionDecimal === 0.0
                && $updatedDay->manualOvertimeCorrectionMinutes === 0
                && $updatedDay->weeklyHoursOverride === null
                && $updatedDay->timesheetRemarkOverride === null
                && $updatedDay->employeeTimesheetNote === null
                && $updatedDay->dayEvents === []
                && !$updatedDay->isFlextimeDay;

            if ($isEmptyDay) {
                unset($days[$dayOfWeek]);
            } else {
                $days[$dayOfWeek] = $updatedDay;
            }

            $weeklyWorkDaysOverride = $existingRow?->weeklyWorkDaysOverride;
            $extraRowVisible = $existingRow !== null && $existingRow->extraRowVisible;

            if ($days === [] && $weeklyWorkDaysOverride === null && !$extraRowVisible) {
                unset($rowsByStaffId[$staffIdString]);
            } else {
                $rowsByStaffId[$staffIdString] = new EmployeeWeekRecord(
                    staffId: $command->staffId,
                    days: $days,
                    weeklyWorkDaysOverride: $weeklyWorkDaysOverride,
                    extraRowVisible: $extraRowVisible,
                );
            }

            $updatedPublishedSnapshot = $weekRecord->publishedSnapshot;
            if ($weekRecord->isPublished() && $weekRecord->publishedSnapshot !== null) {
                /** @var array<string, EmployeeWeekRecord> $pubRowsByStaffId */
                $pubRowsByStaffId = [];
                foreach ($weekRecord->publishedSnapshot->employeeRows as $pubRow) {
                    $pubRowsByStaffId[$pubRow->staffId->toString()] = $pubRow;
                }
                $existingPubRow = $pubRowsByStaffId[$staffIdString] ?? null;
                $pubDays = $existingPubRow !== null ? $existingPubRow->days : [];
                $existingPubDay = $pubDays[$dayOfWeek] ?? null;
                if ($existingPubDay !== null || $overrideValue !== null) {
                    $updatedPubDay = new DayEntryRecord(
                        dayOfWeek: $dayOfWeek,
                        block1: $existingPubDay?->block1,
                        block2: $existingPubDay?->block2,
                        dayNote: $existingPubDay?->dayNote,
                        manualBreakCorrectionMinutes: $existingPubDay->manualBreakCorrectionMinutes ?? 0,
                        manualOvertimeCorrectionDecimal: $existingPubDay->manualOvertimeCorrectionDecimal ?? 0.0,
                        manualOvertimeCorrectionMinutes: $existingPubDay->manualOvertimeCorrectionMinutes ?? 0,
                        weeklyHoursOverride: $existingPubDay?->weeklyHoursOverride,
                        timesheetRemarkOverride: $overrideValue,
                        actualBlock1: $existingPubDay?->actualBlock1,
                        actualBlock2: $existingPubDay?->actualBlock2,
                        actualBreakCorrectionMinutes: $existingPubDay?->actualBreakCorrectionMinutes,
                        actualCorrectionReason: $existingPubDay?->actualCorrectionReason,
                        actualRecordedByDisplayName: $existingPubDay?->actualRecordedByDisplayName,
                        dayEvents: $existingPubDay->dayEvents ?? [],
                        additionalBlocks: $existingPubDay->additionalBlocks ?? [],
                        actualAdditionalBlocks: $existingPubDay->actualAdditionalBlocks ?? [],
                        employeeTimesheetNote: $existingPubDay?->employeeTimesheetNote,
                        autoGenerated: $existingPubDay->autoGenerated ?? false,
                        isFlextimeDay: $existingPubDay->isFlextimeDay ?? false,
                        flextimeLabel: $existingPubDay->flextimeLabel ?? '',
                        planningState: $existingPubDay->planningState ?? PlanningCellState::Manual,
                    );
                    $isPubEmpty = $updatedPubDay->block1 === null
                        && $updatedPubDay->block2 === null
                        && $updatedPubDay->additionalBlocks === []
                        && $updatedPubDay->actualBlock1 === null
                        && $updatedPubDay->actualBlock2 === null
                        && $updatedPubDay->actualAdditionalBlocks === []
                        && $updatedPubDay->dayNote === null
                        && $updatedPubDay->manualBreakCorrectionMinutes === 0
                        && $updatedPubDay->manualOvertimeCorrectionDecimal === 0.0
                        && $updatedPubDay->manualOvertimeCorrectionMinutes === 0
                        && $updatedPubDay->weeklyHoursOverride === null
                        && $updatedPubDay->timesheetRemarkOverride === null
                        && $updatedPubDay->employeeTimesheetNote === null
                        && $updatedPubDay->dayEvents === []
                        && !$updatedPubDay->isFlextimeDay;
                    if ($isPubEmpty) {
                        unset($pubDays[$dayOfWeek]);
                    } else {
                        $pubDays[$dayOfWeek] = $updatedPubDay;
                    }
                    $pubWorkDaysOverride = $existingPubRow?->weeklyWorkDaysOverride;
                    $pubExtraVisible = $existingPubRow !== null && $existingPubRow->extraRowVisible;
                    if ($pubDays === [] && $pubWorkDaysOverride === null && !$pubExtraVisible) {
                        unset($pubRowsByStaffId[$staffIdString]);
                    } else {
                        $pubRowsByStaffId[$staffIdString] = new EmployeeWeekRecord(
                            staffId: $command->staffId,
                            days: $pubDays,
                            weeklyWorkDaysOverride: $pubWorkDaysOverride,
                            extraRowVisible: $pubExtraVisible,
                        );
                    }
                }
                $updatedPublishedSnapshot = new PublishedWeekSnapshot(
                    facilityDayNotices: $weekRecord->publishedSnapshot->facilityDayNotices,
                    employeeRows: array_values($pubRowsByStaffId),
                );
            }

            if ($weekRecord->facilityDayNotices === [] && $rowsByStaffId === [] && !$weekRecord->isPublished()) {
                unset($weeksByIsoYearAndNumber[$targetYear][$isoWeek->week]);
            } else {
                $weeksByIsoYearAndNumber[$targetYear][$isoWeek->week] = new WeekScheduleRecord(
                    weekNumber: $isoWeek->week,
                    facilityDayNotices: $weekRecord->facilityDayNotices,
                    employeeRows: array_values($rowsByStaffId),
                    publishedAt: $weekRecord->publishedAt,
                    publishedByUserId: $weekRecord->publishedByUserId,
                    publishedSnapshot: $updatedPublishedSnapshot,
                );
            }

            $dirtyWeeksByIsoYear[$targetYear][$isoWeek->week] = true;
        }

        $scopedWriter = $this->scopedWorkspaceWriter
            ?? ($this->workspaceRepository instanceof ScopedWorkspaceWriterInterface ? $this->workspaceRepository : null);

        if ($scopedWriter !== null) {
            foreach ($dirtyWeeksByIsoYear as $targetYear => $dirtyWeeks) {
                /** @var list<WeekScheduleRecord> $weeksToSave */
                $weeksToSave = [];
                /** @var list<int> $weeksToDelete */
                $weeksToDelete = [];
                foreach (array_keys($dirtyWeeks) as $dirtyWeekNumber) {
                    if (isset($weeksByIsoYearAndNumber[$targetYear][$dirtyWeekNumber])) {
                        $weeksToSave[] = $weeksByIsoYearAndNumber[$targetYear][$dirtyWeekNumber];
                    } else {
                        $weeksToDelete[] = $dirtyWeekNumber;
                    }
                }
                if ($weeksToSave !== []) {
                    $scopedWriter->saveWeeks($command->facilityId, $targetYear, $weeksToSave);
                }
                foreach ($weeksToDelete as $deletedWeekNumber) {
                    $scopedWriter->deleteWeek($command->facilityId, $targetYear, $deletedWeekNumber);
                }
            }
        } else {
            if ($dirtyWeeksByIsoYear === []) {
                $dirtyWeeksByIsoYear[$command->year] = [];
            }

            foreach (array_keys($dirtyWeeksByIsoYear) as $targetYear) {
                $yearWeeks = $weeksByIsoYearAndNumber[$targetYear];
                ksort($yearWeeks);
                $updatedSnapshot = $snapshotsByIsoYear[$targetYear]->withWeeks(array_values($yearWeeks));
                $this->workspaceRepository->save($updatedSnapshot);
            }
        }

        if ($anyRemarkChanged) {
            $this->signatureChangeNotifier?->notifyMonthDataChanged(
                facilityId: $command->facilityId,
                staffId: $command->staffId,
                year: $command->year,
                month: $command->month,
                source: 'reporting.timesheet_remarks_updated',
                actor: $command->actor,
            );
        }
    }
}
