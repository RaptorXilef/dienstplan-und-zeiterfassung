<?php

declare(strict_types=1);

namespace App\Reporting\Application\YearRollover;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilityPlanningYearUpdaterInterface;
use App\Contracts\TimeTracking\TrackedWorkTimeProviderInterface;
use App\Contracts\Workspace\MultiYearWorkspaceCatalogInterface;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WorkspaceNotLoadedException;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\Reporting\Application\Projection\AnnualWorkspaceProjectionService;
use App\Reporting\Application\Projection\MultiYearReportingWorkspaceResolver;
use App\Reporting\Application\ReportingAccessDeniedException;
use App\Reporting\Application\ReportingFacilityNotFoundException;
use App\Reporting\Application\Security\ReportingAccessPolicy;
use App\Reporting\Application\YearRolloverConflictException;
use App\SharedKernel\Domain\ClockInterface;
use Doctrine\ORM\EntityManagerInterface;

final readonly class ExecuteYearRolloverHandler
{
    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private PlanningWorkspaceRepositoryInterface $workspaceRepository,
        private FacilityPlanningYearUpdaterInterface $planningYearUpdater,
        private AnnualWorkspaceProjectionService $projectionService = new AnnualWorkspaceProjectionService(),
        private ReportingAccessPolicy $accessPolicy = new ReportingAccessPolicy(),
        private ?MultiYearWorkspaceCatalogInterface $workspaceCatalog = null,
        private ?ClockInterface $clock = null,
        private ?TrackedWorkTimeProviderInterface $trackedWorkTimeProvider = null,
        private ?EntityManagerInterface $entityManager = null,
    ) {
    }

    public function handle(ExecuteYearRolloverCommand $command): ExecuteYearRolloverResult
    {
        $targetYear = $command->sourceYear + 1;

        if ($command->sourceYear < WorkspaceSnapshot::MIN_PLANNING_YEAR || $targetYear > WorkspaceSnapshot::MAX_PLANNING_YEAR) {
            throw new \InvalidArgumentException(sprintf('Jahreswechsel von %d nach %d liegt ausserhalb des gueltigen Bereichs.', $command->sourceYear, $targetYear));
        }

        $facility = $this->facilityDirectory->findSummaryById($command->facilityId);
        if (!$this->accessPolicy->canRunYearRollover($command->actor, $command->facilityId, $facility?->carrierId)) {
            throw new ReportingAccessDeniedException('Der Jahreswechsel ist nur fuer berechtigte Rollen erlaubt.');
        }

        if ($facility === null) {
            throw ReportingFacilityNotFoundException::forId($command->facilityId);
        }

        $areas = $this->facilityDirectory->findAreasByFacilityId($command->facilityId);
        $cutoff = $facility->annualSummaryCutoffDate;
        $sourcePeriod = $cutoff->resolvePeriodByEndYear($command->sourceYear);
        $targetPeriod = $cutoff->resolvePeriodByEndYear($targetYear);

        $resolver = new MultiYearReportingWorkspaceResolver($this->workspaceRepository, $this->workspaceCatalog);
        $resolvedSource = $resolver->resolveForPeriod($facility, $areas, $sourcePeriod);
        if ($resolvedSource === null) {
            throw WorkspaceNotLoadedException::forFacilityYear($command->facilityId, $command->sourceYear);
        }

        $sourceSnapshot = $resolvedSource['primarySnapshot'];

        $existingTarget = $this->workspaceRepository->load($command->facilityId, $targetYear);
        $targetHasData = $existingTarget !== null
            && ($existingTarget->staffMembers !== [] || $existingTarget->weeks !== []);

        if ($targetHasData && !$command->options->confirmOverwrite) {
            throw YearRolloverConflictException::targetYearAlreadyHasData($targetYear);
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
            primarySnapshot: $sourceSnapshot,
            snapshotsByYear: $resolvedSource['snapshotsByYear'],
            areasOverride: $areas,
            useTrackedTime: $useTrackedTime,
            scheduleCodeCatalog: $facility->effectiveScheduleCodeCatalog($sourceSnapshot->scheduleCodeTemplates),
            timeTrackingEnabled: $facility->timeTrackingEnabled,
            timeTrackingEnabledFrom: $facility->timeTrackingEnabledFrom,
            today: $today,
            openPastPunchDatesByStaff: $openPastPunchDatesByStaff,
            completedBeforeDate: $completedBeforeDate,
        );

        /** @var list<StaffMemberRecord> $nextYearStaff */
        $nextYearStaff = [];
        $skippedInactiveCount = 0;
        $sortOrder = 0;

        foreach ($projection->allEmployees() as $emp) {
            if (!$emp->staff->isActive && !$command->options->includeInactiveStaff) {
                ++$skippedInactiveCount;
                continue;
            }

            $nextCarryoverLeave = $command->options->carryOverLeave
                ? round($emp->endAccounts->vacationDays, 2)
                : 0.0;

            $nextOvertimeCarryoverMinutes = $command->options->carryOverOvertime
                ? $emp->endOvertimeBalance->toInt()
                : 0;

            $nextAzvDays = $command->options->carryOverAzv
                ? round($emp->staff->azvDays + $emp->endAccounts->azvDays, 2)
                : round($emp->staff->azvDays, 2);

            $nextRegenerationDays = $command->options->carryOverRegeneration
                ? round($emp->staff->regenerationDays + $emp->endAccounts->regenerationDays, 2)
                : round($emp->staff->regenerationDays, 2);

            $nextYearStaff[] = $emp->staff->withOpeningBalances(
                carryoverLeaveDays: $nextCarryoverLeave,
                overtimeCarryoverMinutes: $nextOvertimeCarryoverMinutes,
                azvDays: $nextAzvDays,
                regenerationDays: $nextRegenerationDays,
                sortOrder: $sortOrder,
            );
            ++$sortOrder;
        }

        // Preserve any already-planned future weeks, automation config and schedule code templates;
        // source period data is never deleted or locked.
        $targetSnapshot = new WorkspaceSnapshot(
            facilityId: $facility->id,
            planningYear: $targetYear,
            facilityName: $facility->name,
            facilityType: $facility->type,
            breakCalculationSetting: $facility->breakCalculationSetting,
            areas: $areas,
            staffMembers: $nextYearStaff,
            weeks: $existingTarget->weeks ?? [],
            schemaVersion: WorkspaceSnapshot::CURRENT_SCHEMA_VERSION,
            automationConfig: $existingTarget->automationConfig ?? $sourceSnapshot->automationConfig,
            customQualifications: $facility->customQualifications,
            customKitaRoles: $facility->customKitaRoles,
            overtimeCredits: $existingTarget->overtimeCredits ?? [],
            scheduleCodeTemplates: ($existingTarget !== null && $existingTarget->scheduleCodeTemplates !== [])
                ? $existingTarget->scheduleCodeTemplates
                : $sourceSnapshot->scheduleCodeTemplates,
        );

        $persistRollover = function () use ($targetSnapshot, $command, $targetYear): bool {
            $this->workspaceRepository->save($targetSnapshot);

            if ($command->options->updateFacilityPlanningYear) {
                $this->planningYearUpdater->updatePlanningYear($command->facilityId, $targetYear);

                return true;
            }

            return false;
        };

        if ($this->entityManager !== null) {
            $connection = $this->entityManager->getConnection();
            $connection->beginTransaction();

            try {
                $planningYearUpdated = $persistRollover();
                $connection->commit();
            } catch (\Throwable $exception) {
                if ($connection->isTransactionActive()) {
                    $connection->rollBack();
                }

                throw $exception;
            }
        } else {
            $planningYearUpdated = $persistRollover();
        }

        return new ExecuteYearRolloverResult(
            sourceYear: $command->sourceYear,
            targetYear: $targetYear,
            transferredStaffCount: count($nextYearStaff),
            skippedInactiveCount: $skippedInactiveCount,
            planningYearUpdated: $planningYearUpdated,
            targetSnapshot: $targetSnapshot,
            sourcePeriodKey: $sourcePeriod->periodKey,
            targetPeriodKey: $targetPeriod->periodKey,
        );
    }
}
