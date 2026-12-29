<?php

declare(strict_types=1);

namespace App\Reporting\Application\Export;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Reporting\AnnualSummaryExportProviderInterface;
use App\Contracts\TimeTracking\TrackedWorkTimeProviderInterface;
use App\Contracts\Workspace\MultiYearWorkspaceCatalogInterface;
use App\Reporting\Application\Projection\AnnualWorkspaceProjectionService;
use App\Reporting\Application\Projection\MultiYearReportingWorkspaceResolver;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;

final readonly class AnnualSummaryExportProvider implements AnnualSummaryExportProviderInterface
{
    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private MultiYearWorkspaceCatalogInterface $workspaceCatalog,
        private MultiYearReportingWorkspaceResolver $workspaceResolver,
        private AnnualWorkspaceProjectionService $projectionService,
        private ?ClockInterface $clock = null,
        private ?TrackedWorkTimeProviderInterface $trackedWorkTimeProvider = null,
    ) {
    }

    public function listAvailablePeriods(FacilityId $facilityId): array
    {
        $facility = $this->facilityDirectory->findSummaryById($facilityId);
        if ($facility === null) {
            return [];
        }

        $years = $this->workspaceCatalog->listAvailableYears($facilityId);
        if (!in_array($facility->planningYear, $years, true)) {
            $years[] = $facility->planningYear;
            sort($years);
        }

        $periods = [];
        foreach ($years as $endYear) {
            $period = $facility->annualSummaryCutoffDate->resolvePeriodByEndYear($endYear);
            $periods[] = [
                'period_key' => str_replace('/', '-', $period->periodKey),
                'end_year' => $period->endYear,
                'label' => $period->displayLabel,
                'start_date' => $period->startIso(),
                'end_date' => $period->endIso(),
            ];
        }

        return $periods;
    }

    public function buildAnnualSummaries(FacilityId $facilityId, array $endYears): array
    {
        $facility = $this->facilityDirectory->findSummaryById($facilityId);
        if ($facility === null) {
            throw new \InvalidArgumentException('Einrichtung wurde nicht gefunden.');
        }

        $areas = $this->facilityDirectory->findAreasByFacilityId($facilityId);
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

        $normalizedYears = array_values(array_unique(array_map(intval(...), $endYears)));
        sort($normalizedYears);

        $results = [];
        foreach ($normalizedYears as $endYear) {
            $period = $facility->annualSummaryCutoffDate->resolvePeriodByEndYear($endYear);
            $safePeriodKey = str_replace('/', '-', $period->periodKey);

            $resolved = $this->workspaceResolver->resolveForPeriod($facility, $areas, $period);
            if ($resolved === null) {
                continue;
            }

            $projection = $this->projectionService->projectPeriod(
                period: $period,
                primarySnapshot: $resolved['primarySnapshot'],
                snapshotsByYear: $resolved['snapshotsByYear'],
                areasOverride: $areas,
                useTrackedTime: $useTrackedTime,
                publishedOnly: false,
                scheduleCodeCatalog: $facility->effectiveScheduleCodeCatalog($resolved['primarySnapshot']->scheduleCodeTemplates),
                timeTrackingEnabled: $facility->timeTrackingEnabled,
                timeTrackingEnabledFrom: $facility->timeTrackingEnabledFrom,
                today: $today,
                openPastPunchDatesByStaff: $openPastPunchDatesByStaff,
                completedBeforeDate: $completedBeforeDate,
            );

            $employees = [];
            foreach ($projection->allEmployees() as $employeeProjection) {
                $staff = $employeeProjection->staff;
                $employees[] = [
                    'staff_id' => $staff->id->toString(),
                    'display_name' => $staff->displayName,
                    'short_name' => $staff->shortName,
                    'personnel_number' => $staff->personnelNumber,
                    'area_id' => $staff->areaId?->toString(),
                    'area_name' => $employeeProjection->areaName,
                    'total_target_minutes' => $employeeProjection->totalTargetTime->value,
                    'total_target_formatted' => $employeeProjection->totalTargetTime->format(),
                    'total_net_minutes' => $employeeProjection->totalNetTime->value,
                    'total_net_formatted' => $employeeProjection->totalNetTime->format(),
                    'total_overtime_credit_minutes' => $employeeProjection->totalOvertimeCreditTime->value,
                    'total_overtime_credit_formatted' => $employeeProjection->totalOvertimeCreditTime->format(),
                    'start_overtime_balance_minutes' => $employeeProjection->startOvertimeBalance->value,
                    'start_overtime_balance_formatted' => $employeeProjection->startOvertimeBalance->formatSigned(),
                    'end_overtime_balance_minutes' => $employeeProjection->endOvertimeBalance->value,
                    'end_overtime_balance_formatted' => $employeeProjection->endOvertimeBalance->formatSigned(),
                    'start_accounts' => [
                        'vacation_days' => $employeeProjection->startAccounts->vacationDays,
                        'azv_days' => $employeeProjection->startAccounts->azvDays,
                        'regeneration_days' => $employeeProjection->startAccounts->regenerationDays,
                    ],
                    'end_accounts' => [
                        'vacation_days' => $employeeProjection->endAccounts->vacationDays,
                        'azv_days' => $employeeProjection->endAccounts->azvDays,
                        'regeneration_days' => $employeeProjection->endAccounts->regenerationDays,
                    ],
                    'annual_counters' => [
                        'bildungsurlaub' => $employeeProjection->annualCounters->bildungsurlaub,
                        'krank' => $employeeProjection->annualCounters->krank,
                        'kindkrank' => $employeeProjection->annualCounters->kindkrank,
                        'krank_mit_attest' => $employeeProjection->annualCounters->krankMitAttest,
                        'karenztag' => $employeeProjection->annualCounters->karenztag,
                    ],
                    'custom_annual_counters' => $employeeProjection->customAnnualCounters,
                ];
            }

            $results[$safePeriodKey] = [
                'facility_id' => $facility->id->toString(),
                'facility_name' => $facility->name,
                'period_key' => $period->periodKey,
                'period_label' => $period->displayLabel,
                'start_date' => $period->startIso(),
                'end_date' => $period->endIso(),
                'end_year' => $period->endYear,
                'cutoff_date' => [
                    'month' => $facility->annualSummaryCutoffDate->month,
                    'day' => $facility->annualSummaryCutoffDate->day,
                    'label' => $facility->annualSummaryCutoffDate->formatShortDescription(),
                ],
                'overtime_calculation_source' => $useTrackedTime ? 'tracked_time' : 'schedule',
                'weeks_in_period' => $projection->weeksInYear,
                'employees' => $employees,
            ];
        }

        return $results;
    }
}
