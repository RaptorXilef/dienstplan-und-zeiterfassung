<?php

declare(strict_types=1);

namespace App\StaffManagement\Application\Support;

use App\Contracts\Facility\FacilitySummary;
use App\Contracts\Workspace\MultiYearWorkspaceCatalogInterface;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ScopedWorkspaceWriterInterface;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\IsoWeek;

/**
 * Synchronizes staff members across already-persisted planning years whose ISO-week-extended
 * calendar bounds overlap the staff member's employment interval (entryDate..exitDate).
 *
 * Uses ScopedWorkspaceWriterInterface::saveStaffMembers() so weeks, employee week entries,
 * automation config, and year-specific opening balances remain untouched.
 */
final readonly class CrossYearStaffSynchronizer
{
    public function __construct(
        private ?MultiYearWorkspaceCatalogInterface $workspaceCatalog,
        private PlanningWorkspaceRepositoryInterface $workspaceRepository,
        private ?ScopedWorkspaceWriterInterface $scopedWorkspaceWriter = null,
    ) {
    }

    /**
     * Returns [startIso, endIso] covering the full calendar year plus any overhang days
     * belonging to ISO week 1 and the last ISO week of that year (e.g. 2026 => 2025-12-29..2027-01-03).
     *
     * @return array{0: string, 1: string}
     */
    public static function isoYearExtendedBounds(int $year): array
    {
        $firstWeekMonday = (new IsoWeek($year, 1))->monday()->format('Y-m-d');
        $lastWeekSunday = (new IsoWeek($year, IsoWeek::weeksInYear($year)))->sunday()->format('Y-m-d');

        return [
            min(sprintf('%04d-01-01', $year), $firstWeekMonday),
            max(sprintf('%04d-12-31', $year), $lastWeekSunday),
        ];
    }

    public static function overlapsYear(StaffMemberRecord $staff, int $year): bool
    {
        [$yearStartIso, $yearEndIso] = self::isoYearExtendedBounds($year);

        return ($staff->entryDate === null || $staff->entryDate <= $yearEndIso)
            && ($staff->exitDate === null || $staff->exitDate >= $yearStartIso);
    }

    public function syncAfterCreate(FacilitySummary $facility, StaffMemberRecord $created): void
    {
        if ($this->workspaceCatalog === null) {
            return;
        }

        foreach ($this->workspaceCatalog->listAvailableYears($facility->id) as $year) {
            if ($year === $facility->planningYear || !self::overlapsYear($created, $year)) {
                continue;
            }

            $otherSnapshot = $this->workspaceRepository->load($facility->id, $year);
            if ($otherSnapshot === null) {
                continue;
            }

            $alreadyPresent = false;
            $nextSortOrder = 0;
            foreach ($otherSnapshot->staffMembers as $existing) {
                if ($existing->id->equals($created->id)) {
                    $alreadyPresent = true;
                    break;
                }
                if ($existing->sortOrder >= $nextSortOrder) {
                    $nextSortOrder = $existing->sortOrder + 1;
                }
            }

            if ($alreadyPresent) {
                continue;
            }

            $recordForYear = $this->buildRecordForYear($facility, $created, $otherSnapshot, $year, $nextSortOrder);
            $this->persistStaffMembers($facility->id, $otherSnapshot, [...$otherSnapshot->staffMembers, $recordForYear]);
        }
    }

    public function syncAfterUpdate(FacilitySummary $facility, StaffMemberRecord $before, StaffMemberRecord $after): void
    {
        if ($this->workspaceCatalog === null) {
            return;
        }

        $datesChanged = $before->entryDate !== $after->entryDate || $before->exitDate !== $after->exitDate;

        foreach ($this->workspaceCatalog->listAvailableYears($facility->id) as $year) {
            if ($year === $facility->planningYear) {
                continue;
            }

            $otherSnapshot = $this->workspaceRepository->load($facility->id, $year);
            if ($otherSnapshot === null) {
                continue;
            }

            $alreadyPresent = false;
            $changed = false;
            $nextSortOrder = 0;
            $updatedMembers = [];

            foreach ($otherSnapshot->staffMembers as $existing) {
                if ($existing->sortOrder >= $nextSortOrder) {
                    $nextSortOrder = $existing->sortOrder + 1;
                }

                if ($existing->id->equals($after->id)) {
                    $alreadyPresent = true;
                    if (
                        $datesChanged
                        && ($existing->entryDate !== $after->entryDate || $existing->exitDate !== $after->exitDate)
                    ) {
                        $updatedMembers[] = $existing->withEmploymentDates($after->entryDate, $after->exitDate);
                        $changed = true;
                    } else {
                        $updatedMembers[] = $existing;
                    }
                    continue;
                }

                $updatedMembers[] = $existing;
            }

            if ($alreadyPresent) {
                if ($changed) {
                    $this->persistStaffMembers($facility->id, $otherSnapshot, $updatedMembers);
                }
                continue;
            }

            if (!self::overlapsYear($after, $year)) {
                continue;
            }

            $updatedMembers[] = $this->buildRecordForYear($facility, $after, $otherSnapshot, $year, $nextSortOrder);
            $this->persistStaffMembers($facility->id, $otherSnapshot, $updatedMembers);
        }
    }

    private function buildRecordForYear(
        FacilitySummary $facility,
        StaffMemberRecord $source,
        WorkspaceSnapshot $targetSnapshot,
        int $targetYear,
        int $sortOrder,
    ): StaffMemberRecord {
        $samePeriod = $this->isSameAnnualPeriod($facility, $targetYear);
        [$resolvedAreaId, $resolvedSecondaryAreaIds] = $this->resolveAreaIdsForSnapshot($source, $targetSnapshot);

        $carryoverLeaveDays = $samePeriod ? $source->carryoverLeaveDays : 0.0;
        $overtimeCarryoverMinutes = $samePeriod ? $source->overtimeCarryoverMinutes : 0;

        if ($resolvedAreaId?->toString() === $source->areaId?->toString() && $resolvedSecondaryAreaIds === $source->secondaryAreaIds) {
            return $source->withOpeningBalances(
                carryoverLeaveDays: $carryoverLeaveDays,
                overtimeCarryoverMinutes: $overtimeCarryoverMinutes,
                azvDays: $source->azvDays,
                regenerationDays: $source->regenerationDays,
                sortOrder: $sortOrder,
            );
        }

        return new StaffMemberRecord(
            id: $source->id,
            displayName: $source->displayName,
            personnelNumber: $source->personnelNumber,
            areaId: $resolvedAreaId,
            isMinor: $source->isMinor,
            weeklyWorkDays: $source->weeklyWorkDays,
            weeklyHours: $source->weeklyHours,
            annualLeaveDays: $source->annualLeaveDays,
            carryoverLeaveDays: $carryoverLeaveDays,
            overtimeCarryoverMinutes: $overtimeCarryoverMinutes,
            azvDays: $source->azvDays,
            regenerationDays: $source->regenerationDays,
            sortOrder: $sortOrder,
            isActive: $source->isActive,
            qualification: $source->qualification,
            isKeyHolder: $source->isKeyHolder,
            secondaryAreaIds: $resolvedSecondaryAreaIds,
            shortName: $source->shortName,
            birthDate: $source->birthDate,
            educationStatus: $source->educationStatus,
            educationSpecialization: $source->educationSpecialization,
            countsAsQualifiedSpecialist: $source->countsAsQualifiedSpecialist,
            entryDate: $source->entryDate,
            exitDate: $source->exitDate,
            contractEndDate: $source->contractEndDate,
            probationEndDate: $source->probationEndDate,
            additionalLeaveDays: $source->additionalLeaveDays,
            contractPhases: $source->contractPhases,
            nonFacilityDayRule: $source->nonFacilityDayRule,
            kitaRoles: $source->kitaRoles,
            inactivePeriods: $source->inactivePeriods,
            qualifications: $source->qualifications,
            flextimeConfig: $source->flextimeConfig,
            remoteWorkAllowed: $source->remoteWorkAllowed,
            defaultDistributionMode: $source->defaultDistributionMode,
            defaultFixedWeekdayHours: $source->defaultFixedWeekdayHours,
            shiftTimeTemplates: $source->shiftTimeTemplates,
            isScheduledInRoster: $source->isScheduledInRoster,
            defaultFlexibleDailyHourPool: $source->defaultFlexibleDailyHourPool,
        );
    }

    private function isSameAnnualPeriod(FacilitySummary $facility, int $targetYear): bool
    {
        if ($facility->annualSummaryCutoffDate->isCalendarYear()) {
            return false;
        }

        $sourcePeriod = $facility->annualSummaryCutoffDate->resolvePeriodByEndYear($facility->planningYear);

        return in_array($targetYear, $sourcePeriod->involvedCalendarYears(), true);
    }

    /**
     * @return array{0: ?AreaId, 1: list<AreaId>}
     */
    private function resolveAreaIdsForSnapshot(StaffMemberRecord $source, WorkspaceSnapshot $targetSnapshot): array
    {
        if ($targetSnapshot->areas === []) {
            return [$source->areaId, $source->secondaryAreaIds];
        }

        $availableAreaIds = [];
        foreach ($targetSnapshot->areas as $area) {
            $availableAreaIds[$area->id->toString()] = true;
        }

        $resolvedAreaId = ($source->areaId !== null && isset($availableAreaIds[$source->areaId->toString()]))
            ? $source->areaId
            : null;

        $resolvedSecondaryAreaIds = [];
        foreach ($source->secondaryAreaIds as $secondaryAreaId) {
            if (
                isset($availableAreaIds[$secondaryAreaId->toString()])
                && ($resolvedAreaId === null || !$resolvedAreaId->equals($secondaryAreaId))
            ) {
                $resolvedSecondaryAreaIds[] = $secondaryAreaId;
            }
        }

        return [$resolvedAreaId, $resolvedSecondaryAreaIds];
    }

    /**
     * @param list<StaffMemberRecord> $staffMembers
     */
    private function persistStaffMembers(
        FacilityId $facilityId,
        WorkspaceSnapshot $snapshot,
        array $staffMembers,
    ): void {
        $scopedWriter = $this->scopedWorkspaceWriter
            ?? ($this->workspaceRepository instanceof ScopedWorkspaceWriterInterface ? $this->workspaceRepository : null);

        if ($scopedWriter !== null) {
            $scopedWriter->saveStaffMembers($facilityId, $snapshot->planningYear, $staffMembers);
        } else {
            $this->workspaceRepository->save($snapshot->withStaffMembers($staffMembers));
        }
    }
}
