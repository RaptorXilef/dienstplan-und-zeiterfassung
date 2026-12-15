<?php

declare(strict_types=1);

namespace App\Reporting\Application\EmployeeTimesheet;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceNotLoadedException;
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

        /** @var array<int, WeekScheduleRecord> $weeksByNumber */
        $weeksByNumber = [];
        foreach ($snapshot->weeks as $weekRecord) {
            $weeksByNumber[$weekRecord->weekNumber] = $weekRecord;
        }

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
            if ($dayOfWeek > 5) {
                continue;
            }

            $isoWeek = IsoWeek::fromDate($date);
            if ($isoWeek->year !== $command->year) {
                continue;
            }

            $trimmedOverride = trim($rawRemark);
            $overrideValue = $trimmedOverride === '' ? null : mb_substr($trimmedOverride, 0, 255);

            $weekRecord = $weeksByNumber[$isoWeek->week] ?? new WeekScheduleRecord(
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
                && $updatedDay->dayEvents === [];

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

            if ($weekRecord->facilityDayNotices === [] && $rowsByStaffId === []) {
                unset($weeksByNumber[$isoWeek->week]);
            } else {
                $weeksByNumber[$isoWeek->week] = new WeekScheduleRecord(
                    weekNumber: $isoWeek->week,
                    facilityDayNotices: $weekRecord->facilityDayNotices,
                    employeeRows: array_values($rowsByStaffId),
                );
            }
        }

        ksort($weeksByNumber);
        $updatedSnapshot = $snapshot->withWeeks(array_values($weeksByNumber));
        $this->workspaceRepository->save($updatedSnapshot);
    }
}
