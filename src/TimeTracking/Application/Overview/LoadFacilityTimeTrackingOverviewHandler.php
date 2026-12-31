<?php

declare(strict_types=1);

namespace App\TimeTracking\Application\Overview;

use App\Contracts\AbsenceRequests\RemoteWorkRequestStatusProviderInterface;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\TimeTracking\PlannedShiftLookupInterface;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\StaffEmploymentResolver;
use App\Contracts\Workspace\StaffMemberRecord;
use App\SharedKernel\Domain\ClockInterface;
use App\TimeTracking\Application\Port\TimeRecordRepositoryInterface;
use App\TimeTracking\Application\Port\TimeRecordRevisionRepositoryInterface;
use App\TimeTracking\Application\Port\TimeTrackingAlertAcknowledgmentRepositoryInterface;
use App\TimeTracking\Application\Security\TimeTrackingAccessPolicy;
use App\TimeTracking\Application\TimeTrackingAccessDeniedException;
use App\TimeTracking\Application\TimeTrackingNotFoundException;
use App\TimeTracking\Application\View\TimeRecordViewFormatter;
use App\TimeTracking\Domain\DayWorkTimelineBuilder;
use App\TimeTracking\Domain\ManagementAlertEvaluator;
use App\TimeTracking\Domain\ManagementAlertRecordInput;
use App\TimeTracking\Domain\OvernightShiftPolicy;
use App\TimeTracking\Domain\PunchSessionStatus;
use App\TimeTracking\Domain\RestPeriodEvaluator;
use App\TimeTracking\Domain\TimeEntryConfirmationStatus;
use App\TimeTracking\Infrastructure\Persistence\Entity\TimeRecordEntity;

final readonly class LoadFacilityTimeTrackingOverviewHandler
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
        private TimeRecordRepositoryInterface $timeRecordRepository,
        private TimeRecordRevisionRepositoryInterface $revisionRepository,
        private ClockInterface $clock,
        private ?PlannedShiftLookupInterface $plannedShiftLookup = null,
        private ?RemoteWorkRequestStatusProviderInterface $remoteWorkStatusProvider = null,
        private TimeTrackingAccessPolicy $accessPolicy = new TimeTrackingAccessPolicy(),
        private TimeRecordViewFormatter $formatter = new TimeRecordViewFormatter(),
        private ManagementAlertEvaluator $alertEvaluator = new ManagementAlertEvaluator(),
        private DayWorkTimelineBuilder $timelineBuilder = new DayWorkTimelineBuilder(),
        private OvernightShiftPolicy $overnightPolicy = new OvernightShiftPolicy(),
        private RestPeriodEvaluator $restPeriodEvaluator = new RestPeriodEvaluator(),
        private StaffEmploymentResolver $employmentResolver = new StaffEmploymentResolver(),
        private ?TimeTrackingAlertAcknowledgmentRepositoryInterface $alertAcknowledgmentRepository = null,
    ) {
    }

    public function handle(LoadFacilityTimeTrackingOverviewQuery $query): FacilityTimeTrackingOverviewView
    {
        $facility = $this->facilityDirectory->findSummaryById($query->facilityId);
        if ($facility === null) {
            throw new TimeTrackingNotFoundException('Einrichtung wurde nicht gefunden.');
        }

        if (!$this->accessPolicy->canViewAll($query->actor, $facility)) {
            throw new TimeTrackingAccessDeniedException('Keine Berechtigung zur Einsicht der Team-Stempelzeiten.');
        }

        $year = max(2000, min(2100, $query->year));
        $month = max(1, min(12, $query->month));
        $monthStart = new \DateTimeImmutable(sprintf('%04d-%02d-01 00:00:00', $year, $month));
        $monthEnd = $monthStart->modify('last day of this month');
        $todayIso = $this->clock->today()->format('Y-m-d');
        $defaultEditDateIso = str_starts_with($todayIso, sprintf('%04d-%02d-', $year, $month))
            ? $todayIso
            : $monthStart->format('Y-m-d');

        $isEnabled = $facility->timeTrackingEnabled;

        $areas = $this->facilityDirectory->findAreasByFacilityId($query->facilityId);
        $areaNamesById = [];
        $availableAreas = [];
        foreach ($areas as $area) {
            $areaNamesById[$area->id->toString()] = $area->name;
            if ($this->accessPolicy->canViewStaffInOverview($query->actor, $facility, $area->id)) {
                $availableAreas[] = [
                    'id' => $area->id->toString(),
                    'name' => $area->name,
                ];
            }
        }

        $snapshot = $this->workspaceRepository->load($query->facilityId, $year);
        if ($snapshot === null && $facility->planningYear !== $year) {
            $snapshot = $this->workspaceRepository->load($query->facilityId, $facility->planningYear);
        }

        /** @var array<string, StaffMemberRecord> $staffById */
        $staffById = [];
        $editableStaffOptions = [];
        if ($snapshot !== null) {
            foreach ($snapshot->staffMembers as $member) {
                $staffById[$member->id->toString()] = $member;
                if ($this->accessPolicy->canEditRetroactiveForStaff($query->actor, $facility, $member->areaId)) {
                    $editableStaffOptions[] = [
                        'id' => $member->id->toString(),
                        'displayName' => $member->displayName,
                        'areaName' => $member->areaId !== null ? ($areaNamesById[$member->areaId->toString()] ?? null) : null,
                    ];
                }
            }
        }

        $canEditAny = $isEnabled && $this->accessPolicy->canEditAnyRetroactive($query->actor, $facility) && $editableStaffOptions !== [];

        $defaultStatusFilter = $facility->defaultTeamPresenceFilter === 'all'
            ? LoadFacilityTimeTrackingOverviewQuery::FILTER_ALL
            : LoadFacilityTimeTrackingOverviewQuery::FILTER_PRESENT;
        $statusFilter = in_array($query->statusFilter, [
            LoadFacilityTimeTrackingOverviewQuery::FILTER_ALL,
            LoadFacilityTimeTrackingOverviewQuery::FILTER_PRESENT,
            LoadFacilityTimeTrackingOverviewQuery::FILTER_EDITED,
            LoadFacilityTimeTrackingOverviewQuery::FILTER_PENDING,
            LoadFacilityTimeTrackingOverviewQuery::FILTER_DISPUTED,
            LoadFacilityTimeTrackingOverviewQuery::FILTER_CONFIRMED,
        ], true) ? $query->statusFilter : $defaultStatusFilter;

        $records = $isEnabled
            ? $this->timeRecordRepository->findByFacilityInRange($query->facilityId, $monthStart, $monthEnd)
            : [];

        $recordIds = array_map(
            static fn (TimeRecordEntity $record): string => $record->getId(),
            $records,
        );
        $revisionsByRecordId = $this->revisionRepository->findByTimeRecordIds($recordIds);

        $totalCount = 0;
        $presentCount = 0;
        $editedCount = 0;
        $pendingCount = 0;
        $disputedCount = 0;
        $confirmedCount = 0;
        $filteredViews = [];

        foreach ($records as $record) {
            $staffIdStr = $record->getStaffIdString();
            $staff = $staffById[$staffIdStr] ?? null;
            $staffAreaId = $staff?->areaId;

            if (!$this->accessPolicy->canViewStaffInOverview($query->actor, $facility, $staffAreaId)) {
                continue;
            }

            if ($query->selectedAreaId !== null && ($staffAreaId === null || !$query->selectedAreaId->equals($staffAreaId))) {
                continue;
            }

            ++$totalCount;
            $isCurrentlyPresent = in_array($record->getStatus(), [
                PunchSessionStatus::Working,
                PunchSessionStatus::OnBreak,
            ], true);
            if ($isCurrentlyPresent) {
                ++$presentCount;
            }
            if ($record->wasRetroactivelyEdited()) {
                ++$editedCount;
            }
            if ($record->getConfirmationStatus() === TimeEntryConfirmationStatus::PendingEmployeeConfirmation) {
                ++$pendingCount;
            } elseif ($record->getConfirmationStatus() === TimeEntryConfirmationStatus::DisputedByEmployee) {
                ++$disputedCount;
            } elseif ($record->getConfirmationStatus() === TimeEntryConfirmationStatus::ConfirmedByEmployee) {
                ++$confirmedCount;
            }

            $matchesFilter = match ($statusFilter) {
                LoadFacilityTimeTrackingOverviewQuery::FILTER_PRESENT => $isCurrentlyPresent,
                LoadFacilityTimeTrackingOverviewQuery::FILTER_EDITED => $record->wasRetroactivelyEdited(),
                LoadFacilityTimeTrackingOverviewQuery::FILTER_PENDING => $record->getConfirmationStatus() === TimeEntryConfirmationStatus::PendingEmployeeConfirmation,
                LoadFacilityTimeTrackingOverviewQuery::FILTER_DISPUTED => $record->getConfirmationStatus() === TimeEntryConfirmationStatus::DisputedByEmployee,
                LoadFacilityTimeTrackingOverviewQuery::FILTER_CONFIRMED => $record->getConfirmationStatus() === TimeEntryConfirmationStatus::ConfirmedByEmployee,
                default => true,
            };

            if (!$matchesFilter) {
                continue;
            }

            $areaIdStr = $staffAreaId?->toString();
            $areaName = $areaIdStr !== null ? ($areaNamesById[$areaIdStr] ?? null) : null;
            $staffName = $staff !== null ? $staff->displayName : $staffIdStr;
            $canEditRecord = $staff !== null
                && $this->accessPolicy->canEditRetroactiveForStaff($query->actor, $facility, $staffAreaId);

            $recordPlannedShift = $this->plannedShiftLookup?->findForEmployeeOnDate(
                $query->facilityId,
                $record->getStaffId(),
                $record->getWorkDateIso(),
            );
            $recordTimeline = $this->timelineBuilder->build(
                plannedShift: $recordPlannedShift,
                segments: $record->getSegments(),
                breaks: $record->getBreaks(),
                now: $record->getWorkDateIso() === $todayIso ? $this->clock->now() : null,
                creditedNetMinutes: $record->getNetMinutes(),
                compact: true,
            );

            $filteredViews[] = $this->formatter->formatRecord(
                record: $record,
                staffDisplayName: $staffName,
                areaId: $areaIdStr,
                areaName: $areaName,
                canEdit: $canEditRecord,
                canRespond: false,
                revisions: $revisionsByRecordId[$record->getId()] ?? [],
                dayTimeline: $recordTimeline,
            );
        }

        $now = $this->clock->now();
        $managementAlerts = [];
        $acknowledgedManagementAlerts = [];
        if ($isEnabled) {
            $today = $this->clock->today()->setTime(0, 0, 0);
            $alertWindowStart = $today->modify(sprintf('-%d days', max(1, $facility->alertWindowDays) + 2));
            $alertWindowRecords = $this->timeRecordRepository->findByFacilityInRange(
                $query->facilityId,
                $alertWindowStart,
                $today,
            );

            $alertInputs = [];
            foreach ($alertWindowRecords as $alertRecord) {
                $alertStaffIdStr = $alertRecord->getStaffIdString();
                $alertStaff = $staffById[$alertStaffIdStr] ?? null;
                $alertStaffAreaId = $alertStaff?->areaId;

                if (!$this->accessPolicy->canViewStaffInOverview($query->actor, $facility, $alertStaffAreaId)) {
                    continue;
                }

                if ($query->selectedAreaId !== null && ($alertStaffAreaId === null || !$query->selectedAreaId->equals($alertStaffAreaId))) {
                    continue;
                }

                $alertAreaName = $alertStaffAreaId !== null ? ($areaNamesById[$alertStaffAreaId->toString()] ?? null) : null;
                $alertPhysicalSegments = $alertRecord->getPhysicalSegments();
                $alertBilledSegments = $alertRecord->getSegments();
                $alertIsMinor = $alertStaff !== null
                    && $this->employmentResolver->isMinorOnDate($alertStaff, $alertRecord->getWorkDate());

                $alertInputs[] = new ManagementAlertRecordInput(
                    staffId: $alertStaffIdStr,
                    staffDisplayName: $alertStaff !== null ? $alertStaff->displayName : $alertStaffIdStr,
                    areaName: $alertAreaName,
                    workDateIso: $alertRecord->getWorkDateIso(),
                    statutoryBreakWarningTriggered: $alertRecord->isStatutoryBreakWarningTriggered(),
                    spontaneousOvertimeMinutes: $alertRecord->getSpontaneousOvertimeMinutes(),
                    spontaneousOvertimeReason: $alertRecord->getSpontaneousOvertimeReason(),
                    earlyStartMinutes: $alertRecord->getEarlyStartMinutes(),
                    earlyStartReason: $alertRecord->getEarlyStartReason(),
                    firstStartAt: $this->restPeriodEvaluator->earliestStartAt($alertPhysicalSegments, $alertBilledSegments),
                    lastEndAt: $this->restPeriodEvaluator->latestClosedEndAt($alertPhysicalSegments, $alertBilledSegments),
                    isMinor: $alertIsMinor,
                );
            }

            $evaluatedAlerts = $this->alertEvaluator->evaluate(
                records: $alertInputs,
                referenceDate: $today,
                alertWindowDays: $facility->alertWindowDays,
                breakWarningAlertThresholdCount: $facility->breakWarningAlertThresholdCount,
                spontaneousOvertimeAlertThresholdMinutes: $facility->spontaneousOvertimeAlertThresholdMinutes,
            );

            $acknowledgmentsByKey = ($evaluatedAlerts !== [] && $this->alertAcknowledgmentRepository !== null)
                ? $this->alertAcknowledgmentRepository->findAcknowledgedByFacility($query->facilityId)
                : [];

            foreach ($evaluatedAlerts as $alert) {
                $ack = $acknowledgmentsByKey[$alert->alertKey] ?? null;
                if ($ack !== null) {
                    $acknowledgedManagementAlerts[] = $alert->withAcknowledgment($ack->getAcknowledgedAtUtc());
                } else {
                    $managementAlerts[] = $alert;
                }
            }
        }

        $pendingRemoteWorkRequestCount = ($isEnabled && $this->remoteWorkStatusProvider !== null)
            ? $this->remoteWorkStatusProvider->countPendingForFacility($query->facilityId)
            : 0;

        $openPastRecords = [];
        $activeOvernightRecords = [];
        if ($isEnabled) {
            $todayDate = $this->clock->today()->setTime(0, 0, 0);
            foreach ($this->timeRecordRepository->findOpenBeforeDateByFacility($query->facilityId, $todayDate) as $openRecord) {
                $openStaffIdStr = $openRecord->getStaffIdString();
                $openStaff = $staffById[$openStaffIdStr] ?? null;
                $openStaffAreaId = $openStaff?->areaId;

                if (!$this->accessPolicy->canViewStaffInOverview($query->actor, $facility, $openStaffAreaId)) {
                    continue;
                }
                if ($query->selectedAreaId !== null && ($openStaffAreaId === null || !$query->selectedAreaId->equals($openStaffAreaId))) {
                    continue;
                }

                $openAreaIdStr = $openStaffAreaId?->toString();
                $openAreaName = $openAreaIdStr !== null ? ($areaNamesById[$openAreaIdStr] ?? null) : null;
                $openStaffName = $openStaff !== null ? $openStaff->displayName : $openStaffIdStr;
                $canEditOpenRecord = $openStaff !== null
                    && $this->accessPolicy->canEditRetroactiveForStaff($query->actor, $facility, $openStaffAreaId);

                $formattedOpen = $this->formatter->formatRecord(
                    record: $openRecord,
                    staffDisplayName: $openStaffName,
                    areaId: $openAreaIdStr,
                    areaName: $openAreaName,
                    canEdit: $canEditOpenRecord,
                    canRespond: false,
                    revisions: [],
                );

                if ($this->overnightPolicy->isActiveOvernightFromIntervals(
                    status: $openRecord->getStatus(),
                    workDate: $openRecord->getWorkDate(),
                    physicalSegments: $openRecord->getPhysicalSegments(),
                    billedSegments: $openRecord->getSegments(),
                    now: $now,
                )) {
                    $activeOvernightRecords[] = $formattedOpen;
                } else {
                    $openPastRecords[] = $formattedOpen;
                }
            }
        }

        $todayYear = (int) $this->clock->today()->format('Y');
        $availableYears = range(min($year, $todayYear) - 2, max($year, $todayYear) + 1);

        return new FacilityTimeTrackingOverviewView(
            facilityId: $facility->id->toString(),
            facilityName: $facility->name,
            timeTrackingEnabled: $isEnabled,
            overtimeCalculationSource: $facility->overtimeCalculationSource,
            year: $year,
            month: $month,
            monthLabel: self::MONTH_NAMES[$month].' '.$year,
            selectedMonthValue: sprintf('%04d-%02d', $year, $month),
            selectedAreaId: $query->selectedAreaId?->toString(),
            statusFilter: $statusFilter,
            canEditAny: $canEditAny,
            totalCount: $totalCount,
            editedCount: $editedCount,
            pendingCount: $pendingCount,
            disputedCount: $disputedCount,
            confirmedCount: $confirmedCount,
            records: $filteredViews,
            availableAreas: $availableAreas,
            editableStaffOptions: $editableStaffOptions,
            defaultEditDateIso: $defaultEditDateIso,
            managementAlerts: $managementAlerts,
            alertWindowDays: $facility->alertWindowDays,
            breakWarningAlertThresholdCount: $facility->breakWarningAlertThresholdCount,
            spontaneousOvertimeAlertThresholdMinutes: $facility->spontaneousOvertimeAlertThresholdMinutes,
            pendingRemoteWorkRequestCount: $pendingRemoteWorkRequestCount,
            openPastRecords: $openPastRecords,
            activeOvernightRecords: $activeOvernightRecords,
            presentCount: $presentCount,
            availableYears: $availableYears,
            acknowledgedManagementAlerts: $acknowledgedManagementAlerts,
            acknowledgedAlertsCount: count($acknowledgedManagementAlerts),
            showAcknowledgedAlerts: $query->showAcknowledgedAlerts,
        );
    }
}
