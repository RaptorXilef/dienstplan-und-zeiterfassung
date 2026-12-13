<?php

declare(strict_types=1);

namespace App\Reporting\Application\YearRollover;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\OvertimeCalculationSource;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\Reporting\Application\Projection\AnnualWorkspaceProjectionService;
use App\Reporting\Application\ReportingAccessDeniedException;
use App\Reporting\Application\ReportingFacilityNotFoundException;
use App\Reporting\Application\Security\ReportingAccessPolicy;
use App\SharedKernel\Domain\Minutes;

final readonly class PreviewYearRolloverHandler
{
    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private PlanningWorkspaceRepositoryInterface $workspaceRepository,
        private AnnualWorkspaceProjectionService $projectionService = new AnnualWorkspaceProjectionService(),
        private ReportingAccessPolicy $accessPolicy = new ReportingAccessPolicy(),
    ) {
    }

    public function handle(PreviewYearRolloverQuery $query): YearRolloverPreviewView
    {
        $targetYear = $query->sourceYear + 1;

        if ($query->sourceYear < WorkspaceSnapshot::MIN_PLANNING_YEAR || $targetYear > WorkspaceSnapshot::MAX_PLANNING_YEAR) {
            throw new \InvalidArgumentException(sprintf('Jahreswechsel von %d nach %d liegt ausserhalb des gueltigen Bereichs.', $query->sourceYear, $targetYear));
        }

        $facility = $this->facilityDirectory->findSummaryById($query->facilityId);
        if (!$this->accessPolicy->canRunYearRollover($query->actor, $query->facilityId, $facility?->carrierId)) {
            throw new ReportingAccessDeniedException('Der Jahreswechsel-Assistent ist nur fuer berechtigte Rollen zugaenglich.');
        }

        if ($facility === null) {
            throw ReportingFacilityNotFoundException::forId($query->facilityId);
        }

        $sourceSnapshot = $this->workspaceRepository->load($query->facilityId, $query->sourceYear);
        $existingTarget = $this->workspaceRepository->load($query->facilityId, $targetYear);
        $existingTargetStaffCount = $existingTarget !== null ? count($existingTarget->staffMembers) : 0;
        $existingTargetWeekCount = $existingTarget !== null ? count($existingTarget->weeks) : 0;
        $targetHasData = $existingTargetStaffCount > 0 || $existingTargetWeekCount > 0;

        if ($sourceSnapshot === null) {
            return new YearRolloverPreviewView(
                facilityId: $facility->id->toString(),
                facilityName: $facility->name,
                storageMode: $facility->storageMode,
                workspaceLoaded: false,
                sourceYear: $query->sourceYear,
                targetYear: $targetYear,
                targetYearHasExistingData: $targetHasData,
                existingTargetStaffCount: $existingTargetStaffCount,
                existingTargetWeekCount: $existingTargetWeekCount,
                includedStaffCount: 0,
                excludedInactiveCount: 0,
                options: $query->options,
                staffPreviews: [],
            );
        }

        $areas = $this->facilityDirectory->findAreasByFacilityId($query->facilityId);
        $useTrackedTime = $facility->timeTrackingEnabled
            && $facility->overtimeCalculationSource === OvertimeCalculationSource::TrackedTime;
        $projection = $this->projectionService->project($sourceSnapshot, $areas, $useTrackedTime);

        /** @var list<YearRolloverStaffPreview> $previews */
        $previews = [];
        $includedCount = 0;
        $excludedInactiveCount = 0;

        foreach ($projection->allEmployees() as $emp) {
            $included = $emp->staff->isActive || $query->options->includeInactiveStaff;
            if ($included) {
                ++$includedCount;
            } else {
                ++$excludedInactiveCount;
            }

            $targetLeaveCarryover = $query->options->carryOverLeave
                ? round($emp->endAccounts->vacationDays, 2)
                : 0.0;

            $targetOvertimeMinutes = $query->options->carryOverOvertime
                ? $emp->endOvertimeBalance->toInt()
                : 0;

            $targetAzvDays = $query->options->carryOverAzv
                ? round($emp->endAccounts->azvDays, 2)
                : round($emp->staff->azvDays, 2);

            $targetRegenerationDays = $query->options->carryOverRegeneration
                ? round($emp->endAccounts->regenerationDays, 2)
                : round($emp->staff->regenerationDays, 2);

            $previews[] = new YearRolloverStaffPreview(
                staffId: $emp->staff->id->toString(),
                displayName: $emp->staff->displayName,
                areaName: $emp->areaName,
                isActive: $emp->staff->isActive,
                included: $included,
                annualLeaveDays: $emp->staff->annualLeaveDays,
                sourceEndLeaveDays: $emp->endAccounts->vacationDays,
                targetCarryoverLeaveDays: $targetLeaveCarryover,
                sourceEndOvertimeMinutes: $emp->endOvertimeBalance->toInt(),
                sourceEndOvertimeFormatted: $emp->endOvertimeBalance->formatSigned(),
                targetOvertimeCarryoverMinutes: $targetOvertimeMinutes,
                targetOvertimeCarryoverFormatted: Minutes::fromInt($targetOvertimeMinutes)->formatSigned(),
                sourceEndAzvDays: $emp->endAccounts->azvDays,
                contractAzvDays: $emp->staff->azvDays,
                targetAzvDays: $targetAzvDays,
                sourceEndRegenerationDays: $emp->endAccounts->regenerationDays,
                contractRegenerationDays: $emp->staff->regenerationDays,
                targetRegenerationDays: $targetRegenerationDays,
            );
        }

        return new YearRolloverPreviewView(
            facilityId: $facility->id->toString(),
            facilityName: $facility->name,
            storageMode: $facility->storageMode,
            workspaceLoaded: true,
            sourceYear: $query->sourceYear,
            targetYear: $targetYear,
            targetYearHasExistingData: $targetHasData,
            existingTargetStaffCount: $existingTargetStaffCount,
            existingTargetWeekCount: $existingTargetWeekCount,
            includedStaffCount: $includedCount,
            excludedInactiveCount: $excludedInactiveCount,
            options: $query->options,
            staffPreviews: $previews,
        );
    }
}
