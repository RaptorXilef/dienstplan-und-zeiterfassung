<?php

declare(strict_types=1);

namespace App\Reporting\Application\EmployeeTimesheet;

use App\Contracts\Facility\CarrierDirectoryInterface;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\TimeTracking\TrackedWorkTimeProviderInterface;
use App\Contracts\Workspace\MultiYearWorkspaceCatalogInterface;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\StaffEmploymentResolver;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\Reporting\Application\Port\TimesheetSignatureRepositoryInterface;
use App\Reporting\Application\Projection\AnnualWorkspaceProjectionService;
use App\Reporting\Application\Projection\EmployeeAnnualProjection;
use App\Reporting\Application\Projection\MultiYearReportingWorkspaceResolver;
use App\Reporting\Application\ReportingAccessDeniedException;
use App\Reporting\Application\ReportingFacilityNotFoundException;
use App\Reporting\Application\Security\ReportingAccessPolicy;
use App\Reporting\Application\Security\TimesheetSignatureVisibilityPolicy;
use App\Reporting\Domain\TimesheetSignatureStatus;
use App\SharedKernel\Domain\ClockInterface;
use App\ShiftPlanning\Domain\AbsenceCodeCatalog;

final readonly class BuildBulkMonthlyTimesheetHandler
{
    /** @var array<int, string> */
    private const array MONTH_NAMES = [
        1 => 'Januar',
        2 => 'Februar',
        3 => 'Maerz',
        4 => 'April',
        5 => 'Mai',
        6 => 'Juni',
        7 => 'Juli',
        8 => 'August',
        9 => 'September',
        10 => 'Oktober',
        11 => 'November',
        12 => 'Dezember',
    ];

    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private PlanningWorkspaceRepositoryInterface $workspaceRepository,
        private ClockInterface $clock,
        private BuildEmployeeTimesheetHandler $employeeTimesheetHandler,
        private AnnualWorkspaceProjectionService $projectionService = new AnnualWorkspaceProjectionService(),
        private ReportingAccessPolicy $accessPolicy = new ReportingAccessPolicy(),
        private ?MultiYearWorkspaceCatalogInterface $workspaceCatalog = null,
        private ?TrackedWorkTimeProviderInterface $trackedWorkTimeProvider = null,
        private ?TimesheetSignatureRepositoryInterface $signatureRepository = null,
        private ?CarrierDirectoryInterface $carrierDirectory = null,
        private ?TimesheetSignatureVisibilityPolicy $signatureVisibilityPolicy = null,
    ) {
    }

    public function handle(BuildBulkMonthlyTimesheetQuery $query): BulkMonthlyTimesheetView
    {
        if ($query->year < WorkspaceSnapshot::MIN_PLANNING_YEAR || $query->year > WorkspaceSnapshot::MAX_PLANNING_YEAR) {
            throw new \InvalidArgumentException(sprintf('Planungsjahr muss zwischen %d und %d liegen, erhalten: %d.', WorkspaceSnapshot::MIN_PLANNING_YEAR, WorkspaceSnapshot::MAX_PLANNING_YEAR, $query->year));
        }

        $facility = $this->facilityDirectory->findSummaryById($query->facilityId);
        if (!$this->accessPolicy->canViewBulkMonthlyTimesheet($query->actor, $query->facilityId, $facility?->carrierId)) {
            throw new ReportingAccessDeniedException('Kein Zugriff auf die Sammel-Zeiterfassung.');
        }

        if ($facility === null) {
            throw ReportingFacilityNotFoundException::forId($query->facilityId);
        }

        $today = $this->clock->today()->setTime(0, 0, 0);
        $firstDayOfMonth = new \DateTimeImmutable(sprintf('%04d-%02d-01 00:00:00', $query->year, $query->month), $today->getTimezone());
        $firstDayOfNextMonth = $firstDayOfMonth->modify('+1 month');
        $isCompletedMonth = $today >= $firstDayOfNextMonth;
        $previousMonthDate = $firstDayOfMonth->modify('-1 month');
        $nextMonthDate = $firstDayOfNextMonth;
        $useTrackedTime = $facility->timeTrackingEnabled;

        $areas = $this->facilityDirectory->findAreasByFacilityId($query->facilityId);
        $areaOptions = [];
        $selectedAreaName = null;
        foreach ($areas as $area) {
            $areaIdStr = $area->id->toString();
            $areaOptions[] = [
                'id' => $areaIdStr,
                'name' => $area->name,
            ];
            if ($query->selectedAreaId !== null && $area->id->equals($query->selectedAreaId)) {
                $selectedAreaName = $area->name;
            }
        }

        $period = $facility->annualSummaryCutoffDate->resolvePeriodForDate($firstDayOfMonth);
        $resolver = new MultiYearReportingWorkspaceResolver($this->workspaceRepository, $this->workspaceCatalog);
        $availableYears = $resolver->buildAvailableYears($facility, $query->year, (int) $today->format('Y'));
        $resolved = $resolver->resolveForPeriod($facility, $areas, $period);

        if ($resolved === null) {
            return new BulkMonthlyTimesheetView(
                facilityId: $facility->id->toString(),
                facilityName: $facility->name,
                workspaceLoaded: false,
                isDirty: false,
                year: $query->year,
                month: $query->month,
                monthName: self::MONTH_NAMES[$query->month],
                isCompletedMonth: $isCompletedMonth,
                documentTitle: $isCompletedMonth ? BuildEmployeeTimesheetHandler::TITLE_COMPLETED : BuildEmployeeTimesheetHandler::TITLE_ACTIVE,
                usesTrackedTime: $useTrackedTime,
                selectedAreaId: $query->selectedAreaId?->toString(),
                selectedAreaName: $selectedAreaName,
                areas: $areaOptions,
                availableYears: $availableYears,
                previousYear: (int) $previousMonthDate->format('Y'),
                previousMonth: (int) $previousMonthDate->format('n'),
                nextYear: (int) $nextMonthDate->format('Y'),
                nextMonth: (int) $nextMonthDate->format('n'),
                timesheets: [],
            );
        }

        $snapshot = $resolved['primarySnapshot'];
        $isDirty = $resolved['isDirty'];
        $scheduleCodeCatalog = $facility->effectiveScheduleCodeCatalog($snapshot->scheduleCodeTemplates);
        $activeCatalog = AbsenceCodeCatalog::withScheduleCodeCatalog($scheduleCodeCatalog);

        $openByFacility = ($useTrackedTime && $this->trackedWorkTimeProvider !== null)
            ? $this->trackedWorkTimeProvider->findOpenBeforeDateForFacility($facility->id, $today, $this->clock->now())
            : [];
        /** @var array<string, array<string, true>> $openPastPunchDatesByStaff */
        $openPastPunchDatesByStaff = [];
        foreach ($openByFacility as $staffIdKey => $openDatesMap) {
            foreach ($openDatesMap as $openIsoDate => $_openSummary) {
                $openPastPunchDatesByStaff[$staffIdKey][$openIsoDate] = true;
            }
        }

        $projection = $this->projectionService->projectPeriod(
            period: $period,
            primarySnapshot: $snapshot,
            snapshotsByYear: $resolved['snapshotsByYear'],
            areasOverride: $areas,
            useTrackedTime: $useTrackedTime,
            publishedOnly: $isCompletedMonth,
            scheduleCodeCatalog: $scheduleCodeCatalog,
            timeTrackingEnabled: $facility->timeTrackingEnabled,
            timeTrackingEnabledFrom: $facility->timeTrackingEnabledFrom,
            today: $today,
            openPastPunchDatesByStaff: $openPastPunchDatesByStaff,
        );

        $hasUnpublishedDraftsInMonth = $isCompletedMonth
            && BuildEmployeeTimesheetHandler::hasUnpublishedDraftsForMonth($resolved['snapshotsByYear'], $query->year, $query->month);

        $daysInMonth = (int) $firstDayOfMonth->format('t');
        $activeSignaturesByStaff = $this->signatureRepository?->findActiveForFacilityMonth($facility->id, $query->year, $query->month) ?? [];
        $carrier = $facility->carrierId !== null ? $this->carrierDirectory?->findById($facility->carrierId) : null;
        $visibilityPolicy = $this->signatureVisibilityPolicy ?? new TimesheetSignatureVisibilityPolicy($this->accessPolicy);
        $canViewSignatureCounts = $isCompletedMonth && $visibilityPolicy->canViewFacilitySignatures($query->actor, $facility, $carrier);
        $signedSignatureCount = 0;
        $changedSignatureCount = 0;
        $unsignedSignatureCount = 0;
        /** @var list<EmployeeTimesheetView> $timesheets */
        $timesheets = [];

        foreach ($projection->allEmployees() as $employee) {
            if ($query->selectedAreaId !== null && ($employee->staff->areaId === null || !$employee->staff->areaId->equals($query->selectedAreaId))) {
                continue;
            }

            if (!$this->isActiveOnAtLeastOneDayInMonth($employee, $query->year, $query->month, $daysInMonth)) {
                continue;
            }

            $staffIdKey = $employee->staff->id->toString();
            $timesheetView = $this->employeeTimesheetHandler->buildEmployeeView(
                facility: $facility,
                employee: $employee,
                period: $period,
                year: $query->year,
                month: $query->month,
                today: $today,
                isDirty: $isDirty,
                useTrackedTime: $useTrackedTime,
                actor: $query->actor,
                activeCatalog: $activeCatalog,
                selectableStaff: [],
                availableYears: $availableYears,
                openPastPunchesByDate: $openByFacility[$staffIdKey] ?? [],
                activeSignatureOverride: $activeSignaturesByStaff[$staffIdKey] ?? null,
                hasActiveSignatureOverride: true,
                carrierOverride: $carrier,
                hasCarrierOverride: true,
                includeSignatureImageDataUri: $query->includeSignatureImageDataUri,
            );
            $timesheets[] = $timesheetView;

            if ($canViewSignatureCounts && $timesheetView->signatureSummary !== null) {
                match ($timesheetView->signatureSummary->status) {
                    TimesheetSignatureStatus::Valid => ++$signedSignatureCount,
                    TimesheetSignatureStatus::ChangedAfterSignature => ++$changedSignatureCount,
                    TimesheetSignatureStatus::Unsigned => ++$unsignedSignatureCount,
                };
            }
        }

        return new BulkMonthlyTimesheetView(
            facilityId: $facility->id->toString(),
            facilityName: $facility->name,
            workspaceLoaded: true,
            isDirty: $isDirty,
            year: $query->year,
            month: $query->month,
            monthName: self::MONTH_NAMES[$query->month],
            isCompletedMonth: $isCompletedMonth,
            documentTitle: $isCompletedMonth ? BuildEmployeeTimesheetHandler::TITLE_COMPLETED : BuildEmployeeTimesheetHandler::TITLE_ACTIVE,
            usesTrackedTime: $useTrackedTime,
            selectedAreaId: $query->selectedAreaId?->toString(),
            selectedAreaName: $selectedAreaName,
            areas: $areaOptions,
            availableYears: $availableYears,
            previousYear: (int) $previousMonthDate->format('Y'),
            previousMonth: (int) $previousMonthDate->format('n'),
            nextYear: (int) $nextMonthDate->format('Y'),
            nextMonth: (int) $nextMonthDate->format('n'),
            timesheets: $timesheets,
            canViewSignatureCounts: $canViewSignatureCounts,
            signedSignatureCount: $signedSignatureCount,
            changedSignatureCount: $changedSignatureCount,
            unsignedSignatureCount: $unsignedSignatureCount,
            hasUnpublishedDraftsInMonth: $hasUnpublishedDraftsInMonth,
        );
    }

    private function isActiveOnAtLeastOneDayInMonth(
        EmployeeAnnualProjection $employee,
        int $year,
        int $month,
        int $daysInMonth,
    ): bool {
        $employmentResolver = new StaffEmploymentResolver();
        for ($day = 1; $day <= $daysInMonth; ++$day) {
            $isoDate = sprintf('%04d-%02d-%02d', $year, $month, $day);
            $projected = $employee->daysByIsoDate[$isoDate] ?? null;
            if ($projected === null) {
                $date = new \DateTimeImmutable($isoDate, new \DateTimeZone('UTC'));
                if ($employmentResolver->isEmployedAndActiveOnDate($employee->staff, $date)) {
                    return true;
                }
                continue;
            }

            if ($projected->isActiveDay) {
                return true;
            }
        }

        return false;
    }
}
