<?php

declare(strict_types=1);

namespace App\Reporting\Application\Projection;

use App\Contracts\Facility\FacilitySummary;
use App\Contracts\Facility\OvertimeCalculationSource;
use App\Contracts\Reporting\StaffBalanceProjectionProviderInterface;
use App\Contracts\Reporting\StaffBalanceSummary;
use App\Contracts\TimeTracking\TrackedWorkTimeProviderInterface;
use App\Contracts\Workspace\MultiYearWorkspaceCatalogInterface;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\IsoWeek;
use App\SharedKernel\Domain\StaffId;

final readonly class ReportingStaffBalanceProjectionAdapter implements StaffBalanceProjectionProviderInterface
{
    public function __construct(
        private PlanningWorkspaceRepositoryInterface $workspaceRepository,
        private AnnualWorkspaceProjectionService $projectionService,
        private ClockInterface $clock,
        private ?MultiYearWorkspaceCatalogInterface $workspaceCatalog = null,
        private ?TrackedWorkTimeProviderInterface $trackedWorkTimeProvider = null,
    ) {
    }

    public function projectForStaff(
        FacilitySummary $facility,
        StaffId $staffId,
        ?\DateTimeImmutable $referenceDate = null,
        array $preloadedSnapshotsByYear = [],
    ): ?StaffBalanceSummary {
        $today = $this->clock->today();
        $effectiveRef = $referenceDate ?? $today;
        $period = $facility->annualSummaryCutoffDate->resolvePeriodForDate($effectiveRef);

        $involvedYears = $period->involvedCalendarYears();
        $neededYears = array_values(array_unique(array_merge(
            $involvedYears,
            [
                IsoWeek::fromDate($period->startDate)->year,
                IsoWeek::fromDate($period->endDate)->year,
            ],
        )));

        $snapshotsByYear = $preloadedSnapshotsByYear;
        foreach ($neededYears as $year) {
            if (
                !isset($snapshotsByYear[$year])
                && $year >= WorkspaceSnapshot::MIN_PLANNING_YEAR
                && $year <= WorkspaceSnapshot::MAX_PLANNING_YEAR
            ) {
                $loaded = $this->workspaceRepository->load($facility->id, $year);
                if ($loaded !== null) {
                    $snapshotsByYear[$year] = $loaded;
                }
            }
        }

        $primarySnapshot = null;
        $staffMember = null;
        $endYearSnapshot = $snapshotsByYear[$period->endYear] ?? null;
        if ($endYearSnapshot !== null) {
            $found = $this->findStaffInSnapshot($endYearSnapshot, $staffId);
            if ($found !== null) {
                $primarySnapshot = $endYearSnapshot;
                $staffMember = $found;
            }
        }

        if ($primarySnapshot === null) {
            foreach (array_reverse($involvedYears) as $year) {
                $candidate = $snapshotsByYear[$year] ?? null;
                if ($candidate === null) {
                    continue;
                }
                $found = $this->findStaffInSnapshot($candidate, $staffId);
                if ($found !== null) {
                    $primarySnapshot = $candidate;
                    $staffMember = $found;
                    break;
                }
            }
        }

        if ($primarySnapshot === null) {
            $resolver = new MultiYearReportingWorkspaceResolver($this->workspaceRepository, $this->workspaceCatalog);
            $resolved = $resolver->resolveForPeriod($facility, [], $period);
            if ($resolved === null) {
                return null;
            }
            $primarySnapshot = $resolved['primarySnapshot'];
            foreach ($resolved['snapshotsByYear'] as $yr => $snap) {
                $snapshotsByYear[$yr] ??= $snap;
            }
            $staffMember = $this->findStaffInSnapshot($primarySnapshot, $staffId);
        }

        if ($staffMember === null) {
            return null;
        }

        $singleStaffPrimarySnapshot = new WorkspaceSnapshot(
            facilityId: $primarySnapshot->facilityId,
            planningYear: $primarySnapshot->planningYear,
            facilityName: $primarySnapshot->facilityName,
            facilityType: $primarySnapshot->facilityType,
            breakCalculationSetting: $primarySnapshot->breakCalculationSetting,
            areas: $primarySnapshot->areas,
            staffMembers: [$staffMember],
            weeks: $primarySnapshot->weeks,
            schemaVersion: $primarySnapshot->schemaVersion,
            automationConfig: $primarySnapshot->automationConfig,
            customQualifications: $primarySnapshot->customQualifications,
            customKitaRoles: $primarySnapshot->customKitaRoles,
            overtimeCredits: $primarySnapshot->overtimeCredits,
            scheduleCodeTemplates: $primarySnapshot->scheduleCodeTemplates,
        );

        /** @var array<string, array<string, true>> $openPastPunchDatesByStaff */
        $openPastPunchDatesByStaff = [];
        if ($facility->timeTrackingEnabled && $this->trackedWorkTimeProvider !== null) {
            $openPast = $this->trackedWorkTimeProvider->findOpenBeforeDateForFacility(
                $facility->id,
                $today,
                $this->clock->now(),
            );
            $staffKey = $staffId->toString();
            foreach (array_keys($openPast[$staffKey] ?? []) as $openDateIso) {
                $openPastPunchDatesByStaff[$staffKey][$openDateIso] = true;
            }
        }

        $projection = $this->projectionService->projectPeriod(
            period: $period,
            primarySnapshot: $singleStaffPrimarySnapshot,
            snapshotsByYear: $snapshotsByYear,
            useTrackedTime: $facility->timeTrackingEnabled
                && $facility->overtimeCalculationSource === OvertimeCalculationSource::TrackedTime,
            publishedOnly: false,
            scheduleCodeCatalog: $facility->effectiveScheduleCodeCatalog($primarySnapshot->scheduleCodeTemplates),
            timeTrackingEnabled: $facility->timeTrackingEnabled,
            timeTrackingEnabledFrom: $facility->timeTrackingEnabledFrom,
            today: $today,
            openPastPunchDatesByStaff: $openPastPunchDatesByStaff,
        );

        $empProjection = $projection->employeesByStaffId[$staffId->toString()] ?? null;
        if ($empProjection === null) {
            return null;
        }

        return new StaffBalanceSummary(
            remainingLeaveDays: $empProjection->endAccounts->vacationDays,
            remainingAzvDays: $empProjection->endAccounts->azvDays,
            remainingRegenerationDays: $empProjection->endAccounts->regenerationDays,
            overtimeBalanceMinutes: $empProjection->endOvertimeBalance->toInt(),
            overtimeBalanceFormatted: $empProjection->endOvertimeBalance->formatSigned(),
        );
    }

    private function findStaffInSnapshot(WorkspaceSnapshot $snapshot, StaffId $staffId): ?StaffMemberRecord
    {
        foreach ($snapshot->staffMembers as $member) {
            if ($member->id->equals($staffId)) {
                return $member;
            }
        }

        return null;
    }
}
