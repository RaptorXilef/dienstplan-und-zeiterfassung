<?php

declare(strict_types=1);

namespace App\Reporting\Application\YearRollover;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\TimeTracking\TrackedWorkTimeProviderInterface;
use App\Contracts\Workspace\MultiYearWorkspaceCatalogInterface;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\Reporting\Application\Projection\AnnualWorkspaceProjectionService;
use App\Reporting\Application\Projection\MultiYearReportingWorkspaceResolver;
use App\Reporting\Application\ReportingAccessDeniedException;
use App\Reporting\Application\ReportingFacilityNotFoundException;
use App\Reporting\Application\Security\ReportingAccessPolicy;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\Minutes;

final readonly class PreviewYearRolloverHandler
{
    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private PlanningWorkspaceRepositoryInterface $workspaceRepository,
        private AnnualWorkspaceProjectionService $projectionService = new AnnualWorkspaceProjectionService(),
        private ReportingAccessPolicy $accessPolicy = new ReportingAccessPolicy(),
        private ?MultiYearWorkspaceCatalogInterface $workspaceCatalog = null,
        private ?ClockInterface $clock = null,
        private ?TrackedWorkTimeProviderInterface $trackedWorkTimeProvider = null,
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

        $areas = $this->facilityDirectory->findAreasByFacilityId($query->facilityId);
        $cutoff = $facility->annualSummaryCutoffDate;
        $sourcePeriod = $cutoff->resolvePeriodByEndYear($query->sourceYear);
        $targetPeriod = $cutoff->resolvePeriodByEndYear($targetYear);

        $resolver = new MultiYearReportingWorkspaceResolver($this->workspaceRepository, $this->workspaceCatalog);
        $resolvedSource = $resolver->resolveForPeriod($facility, $areas, $sourcePeriod);

        $existingTarget = $this->workspaceRepository->load($query->facilityId, $targetYear);
        $existingTargetStaffCount = $existingTarget !== null ? count($existingTarget->staffMembers) : 0;
        $existingTargetWeekCount = $existingTarget !== null ? count($existingTarget->weeks) : 0;
        $targetHasData = $existingTargetStaffCount > 0 || $existingTargetWeekCount > 0;

        if ($resolvedSource === null) {
            return new YearRolloverPreviewView(
                facilityId: $facility->id->toString(),
                facilityName: $facility->name,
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
                sourcePeriodKey: $sourcePeriod->periodKey,
                sourcePeriodDisplayLabel: $sourcePeriod->displayLabel,
                targetPeriodKey: $targetPeriod->periodKey,
                targetPeriodDisplayLabel: $targetPeriod->displayLabel,
                cutoffDateLabel: $cutoff->formatGerman(),
                cutoffIsCalendarYear: $cutoff->isCalendarYear(),
                showAzvColumn: $facility->effectiveAzvEnabled,
                showRtColumn: $facility->effectiveRtEnabled,
                azvEnabled: $facility->effectiveAzvEnabled,
                rtEnabled: $facility->effectiveRtEnabled,
            );
        }

        $useTrackedTime = $facility->timeTrackingEnabled;
        $today = $this->clock?->today()->setTime(0, 0, 0);
        $completedBeforeDate = $today?->modify('first day of this month')->setTime(0, 0, 0);

        /** @var array<string, array<string, true>> $openPastPunchDatesByStaff */
        $openPastPunchDatesByStaff = [];
        if ($useTrackedTime && $today !== null && $this->trackedWorkTimeProvider !== null) {
            $openByFacility = $this->trackedWorkTimeProvider->findOpenBeforeDateForFacility(
                $facility->id,
                $today,
                $this->clock->now(),
            );
            foreach ($openByFacility as $staffIdKey => $openDatesMap) {
                foreach ($openDatesMap as $openIsoDate => $_openSummary) {
                    $openPastPunchDatesByStaff[$staffIdKey][$openIsoDate] = true;
                }
            }
        }

        $projection = $this->projectionService->projectPeriod(
            period: $sourcePeriod,
            primarySnapshot: $resolvedSource['primarySnapshot'],
            snapshotsByYear: $resolvedSource['snapshotsByYear'],
            areasOverride: $areas,
            useTrackedTime: $useTrackedTime,
            scheduleCodeCatalog: $facility->effectiveScheduleCodeCatalog($resolvedSource['primarySnapshot']->scheduleCodeTemplates),
            timeTrackingEnabled: $facility->timeTrackingEnabled,
            timeTrackingEnabledFrom: $facility->timeTrackingEnabledFrom,
            today: $today,
            openPastPunchDatesByStaff: $openPastPunchDatesByStaff,
            completedBeforeDate: $completedBeforeDate,
        );

        /** @var list<YearRolloverStaffPreview> $previews */
        $previews = [];
        $includedCount = 0;
        $excludedInactiveCount = 0;
        $hasAnyAzv = false;
        $hasAnyRt = false;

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
                ? round($emp->staff->azvDays + $emp->endAccounts->azvDays, 2)
                : round($emp->staff->azvDays, 2);

            $targetRegenerationDays = $query->options->carryOverRegeneration
                ? round($emp->staff->regenerationDays + $emp->endAccounts->regenerationDays, 2)
                : round($emp->staff->regenerationDays, 2);

            if (
                abs($emp->endAccounts->azvDays) > 0.0001
                || abs($emp->staff->azvDays) > 0.0001
                || abs($targetAzvDays) > 0.0001
            ) {
                $hasAnyAzv = true;
            }
            if (
                abs($emp->endAccounts->regenerationDays) > 0.0001
                || abs($emp->staff->regenerationDays) > 0.0001
                || abs($targetRegenerationDays) > 0.0001
            ) {
                $hasAnyRt = true;
            }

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
            sourcePeriodKey: $sourcePeriod->periodKey,
            sourcePeriodDisplayLabel: $sourcePeriod->displayLabel,
            targetPeriodKey: $targetPeriod->periodKey,
            targetPeriodDisplayLabel: $targetPeriod->displayLabel,
            cutoffDateLabel: $cutoff->formatGerman(),
            cutoffIsCalendarYear: $cutoff->isCalendarYear(),
            showAzvColumn: $facility->effectiveAzvEnabled || $hasAnyAzv,
            showRtColumn: $facility->effectiveRtEnabled || $hasAnyRt,
            azvEnabled: $facility->effectiveAzvEnabled,
            rtEnabled: $facility->effectiveRtEnabled,
        );
    }
}
