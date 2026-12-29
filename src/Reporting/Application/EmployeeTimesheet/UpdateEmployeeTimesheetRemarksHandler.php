<?php

declare(strict_types=1);

namespace App\Reporting\Application\EmployeeTimesheet;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Reporting\TimesheetSignatureChangeNotifierInterface;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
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

final readonly class UpdateEmployeeTimesheetRemarksHandler
{
    public const int MAX_NOTE_LENGTH = 300;

    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private PlanningWorkspaceRepositoryInterface $workspaceRepository,
        private ReportingAccessPolicy $accessPolicy = new ReportingAccessPolicy(),
        private ?TimesheetSignatureChangeNotifierInterface $signatureChangeNotifier = null,
        private ?ScopedWorkspaceWriterInterface $scopedWorkspaceWriter = null,
    ) {
    }

    public function handle(UpdateEmployeeTimesheetRemarksCommand $command): void
    {
        $facility = $this->facilityDirectory->findSummaryById($command->facilityId);
        if (!$this->accessPolicy->canEditEmployeeOwnTimesheetRemarks($command->actor, $command->facilityId, $command->staffId, $facility?->carrierId)) {
            throw new ReportingAccessDeniedException('Keine Berechtigung zum Bearbeiten dieser Mitarbeiter-Bemerkungen.');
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
        $anyNoteChanged = false;

        $monthPrefix = sprintf('%04d-%02d-', $command->year, $command->month);
        $staffIdString = $command->staffId->toString();

        foreach ($command->employeeNotesByIsoDate as $isoDate => $rawNote) {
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

            $trimmedNote = trim($rawNote);
            $noteValue = $trimmedNote === '' ? null : mb_substr($trimmedNote, 0, self::MAX_NOTE_LENGTH);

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

            if ($existingDay === null && $noteValue === null) {
                continue;
            }

            if ($existingDay?->employeeTimesheetNote !== $noteValue) {
                $anyNoteChanged = true;
            }

            $updatedDay = $existingDay !== null
                ? $existingDay->withEmployeeTimesheetNote($noteValue)
                : new DayEntryRecord(
                    dayOfWeek: $dayOfWeek,
                    employeeTimesheetNote: $noteValue,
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
                if ($existingPubDay !== null || $noteValue !== null) {
                    $updatedPubDay = $existingPubDay !== null
                        ? $existingPubDay->withEmployeeTimesheetNote($noteValue)
                        : new DayEntryRecord(dayOfWeek: $dayOfWeek, employeeTimesheetNote: $noteValue);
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

        if ($anyNoteChanged) {
            $this->signatureChangeNotifier?->notifyMonthDataChanged(
                facilityId: $command->facilityId,
                staffId: $command->staffId,
                year: $command->year,
                month: $command->month,
                source: 'reporting.employee_timesheet_remarks_updated',
                actor: $command->actor,
            );
        }
    }
}
