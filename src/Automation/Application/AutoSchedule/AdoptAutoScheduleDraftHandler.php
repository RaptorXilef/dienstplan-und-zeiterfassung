<?php

declare(strict_types=1);

namespace App\Automation\Application\AutoSchedule;

use App\Automation\Application\AutomationAccessPolicy;
use App\Automation\Domain\ApplyConflictMode;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceNotLoadedException;

final readonly class AdoptAutoScheduleDraftHandler
{
    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private PlanningWorkspaceRepositoryInterface $workspaceRepository,
        private AutoScheduleDraftStoreInterface $draftStore,
        private AutomationAccessPolicy $accessPolicy = new AutomationAccessPolicy(),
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

        // Re-verify area scope during adopt so out-of-scope rows in existing workspace can never be overwritten
        foreach ($draft->weeks as $draftWeek) {
            $currentWeek = $existingWeeksByNumber[$draftWeek->weekNumber] ?? new WeekScheduleRecord($draftWeek->weekNumber);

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
                if ($draft->conflictMode === ApplyConflictMode::PreserveAbsencesAndExisting && $existingRow !== null) {
                    $mergedDays = $draftRow->days;
                    foreach ($existingRow->days as $dayOfWeek => $existingDay) {
                        if ($this->isProtectedManualShift($existingDay)) {
                            $mergedDays[$dayOfWeek] = $existingDay;
                        }
                    }
                    ksort($mergedDays);

                    $mergedRows[$staffKey] = new EmployeeWeekRecord(
                        staffId: $draftRow->staffId,
                        days: $mergedDays,
                        weeklyWorkDaysOverride: $draftRow->weeklyWorkDaysOverride,
                        extraRowVisible: $draftRow->extraRowVisible,
                    );
                } else {
                    $mergedRows[$staffKey] = $draftRow;
                }
            }

            $existingWeeksByNumber[$draftWeek->weekNumber] = $currentWeek->withDraftContent(
                facilityDayNotices: $currentWeek->facilityDayNotices,
                employeeRows: array_values($mergedRows),
            );
        }

        $this->workspaceRepository->save($snapshot->withWeeks(array_values($existingWeeksByNumber)));
        $this->draftStore->delete($facility->id, $facility->planningYear, $command->draftId);

        return new AdoptedAutoScheduleResult(
            planningYear: $facility->planningYear,
            fromWeek: $draft->fromWeek,
            toWeek: $draft->toWeek,
            assignedShifts: $draft->diagnostics->assignedShifts,
            preservedAbsences: $draft->diagnostics->preservedAbsences,
            preservedExistingShifts: $draft->diagnostics->preservedExistingShifts,
        );
    }

    private function isProtectedManualShift(DayEntryRecord $entry): bool
    {
        if ($entry->autoGenerated) {
            return false;
        }

        return $entry->block1 !== null
            || $entry->block2 !== null
            || $entry->additionalBlocks !== []
            || $entry->dayNote !== null;
    }
}
