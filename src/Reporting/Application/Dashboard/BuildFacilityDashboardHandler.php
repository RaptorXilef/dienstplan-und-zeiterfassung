<?php

declare(strict_types=1);

namespace App\Reporting\Application\Dashboard;

use App\Contracts\AbsenceRequests\AbsenceRequestsDashboardProviderInterface;
use App\Contracts\AbsenceRequests\AbsenceRequestsDashboardSummary;
use App\Contracts\Facility\CarrierDirectoryInterface;
use App\Contracts\Facility\FacilityAreaSummary;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilitySummary;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\Permission;
use App\Contracts\Security\UserRole;
use App\Contracts\ShiftPlanning\ShiftChangeDashboardProviderInterface;
use App\Contracts\ShiftPlanning\ShiftChangeDashboardSummary;
use App\Contracts\TimeTracking\DashboardPunchStatus;
use App\Contracts\TimeTracking\LiveStaffPresenceEntry;
use App\Contracts\TimeTracking\TimeTrackingDashboardProviderInterface;
use App\Contracts\TimeTracking\TimeTrackingDashboardSummary;
use App\Contracts\TimeTracking\TrackedWorkTimeProviderInterface;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffEmploymentResolver;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\StaffSecondmentLookupInterface;
use App\Contracts\Workspace\StaffSecondmentRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\Reporting\Application\EmployeeTimesheet\BuildEmployeeTimesheetHandler;
use App\Reporting\Application\Port\TimesheetSignatureRepositoryInterface;
use App\Reporting\Application\Projection\AnnualWorkspaceProjectionService;
use App\Reporting\Application\Projection\WorkspaceAnnualProjection;
use App\Reporting\Application\ReportingAccessDeniedException;
use App\Reporting\Application\ReportingFacilityNotFoundException;
use App\Reporting\Application\Security\ReportingAccessPolicy;
use App\Reporting\Domain\TimesheetSignatureStatus;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\IsoWeek;
use App\SharedKernel\Domain\StaffId;
use App\ShiftPlanning\Domain\AbsenceCategory;
use App\ShiftPlanning\Domain\AbsenceCodeCatalog;

final readonly class BuildFacilityDashboardHandler
{
    private const int CERTIFICATE_EXPIRY_WARNING_DAYS = 60;
    private const int EES_REMINDER_LOOKBACK_MONTHS = 3;
    private const int MAX_OWN_REQUEST_ITEMS = 5;

    /** @var array<int, string> */
    private const array WEEKDAY_LONG = [
        1 => 'Montag',
        2 => 'Dienstag',
        3 => 'Mittwoch',
        4 => 'Donnerstag',
        5 => 'Freitag',
        6 => 'Samstag',
        7 => 'Sonntag',
    ];

    /** @var array<int, string> */
    private const array WEEKDAY_SHORT = [
        1 => 'Mo',
        2 => 'Di',
        3 => 'Mi',
        4 => 'Do',
        5 => 'Fr',
        6 => 'Sa',
        7 => 'So',
    ];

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
        private TimeTrackingDashboardProviderInterface $timeTrackingDashboardProvider,
        private AbsenceRequestsDashboardProviderInterface $absenceRequestsDashboardProvider,
        private ShiftChangeDashboardProviderInterface $shiftChangeDashboardProvider,
        private ClockInterface $clock,
        private ReportingAccessPolicy $accessPolicy = new ReportingAccessPolicy(),
        private AbsenceCodeCatalog $absenceCatalog = new AbsenceCodeCatalog(),
        private StaffEmploymentResolver $employmentResolver = new StaffEmploymentResolver(),
        private ?TimesheetSignatureRepositoryInterface $signatureRepository = null,
        private ?BuildEmployeeTimesheetHandler $timesheetHandler = null,
        private ?AnnualWorkspaceProjectionService $projectionService = null,
        private ?TrackedWorkTimeProviderInterface $trackedWorkTimeProvider = null,
        private ?StaffSecondmentLookupInterface $secondmentLookup = null,
        private ?CarrierDirectoryInterface $carrierDirectory = null,
    ) {
    }

    public function handle(BuildFacilityDashboardQuery $query): FacilityDashboardView
    {
        $actor = $query->actor;
        $facility = $this->facilityDirectory->findSummaryById($query->facilityId);

        $isInTenantScope = $this->accessPolicy->canAccessFacility($actor, $query->facilityId, $facility?->carrierId)
            && $actor->hasEffectivePermission(Permission::FacilityView);
        $isPersonalHomeOnly = !$isInTenantScope
            && $this->accessPolicy->canAccessPersonalHomeFacility($actor, $query->facilityId, $facility?->carrierId);

        if (!$isInTenantScope && !$isPersonalHomeOnly) {
            throw new ReportingAccessDeniedException('Keine Berechtigung fuer das Einrichtungs-Dashboard.');
        }

        if ($facility === null) {
            throw new ReportingFacilityNotFoundException('Einrichtung wurde nicht gefunden.');
        }

        $today = $this->clock->today()->setTime(0, 0, 0);
        $todayIso = $today->format('Y-m-d');
        $todayIsoWeek = IsoWeek::fromDate($today);
        $todayWeekday = (int) $today->format('N');
        $isWeekend = $todayWeekday > 5;
        $timeTrackingEnabled = $facility->timeTrackingEnabled;

        $primarySnapshot = $this->workspaceRepository->load($facility->id, $facility->planningYear);
        $isDirty = $this->workspaceRepository->isDirty($facility->id, $facility->planningYear);
        $workspaceLoaded = $primarySnapshot !== null;

        /** @var array<int, ?WorkspaceSnapshot> $snapshotsByYear */
        $snapshotsByYear = [
            $facility->planningYear => $primarySnapshot,
        ];

        $areas = $primarySnapshot->areas ?? $this->facilityDirectory->findAreasByFacilityId($facility->id);

        /** @var array<string, string> $areaNamesById */
        $areaNamesById = [];
        foreach ($areas as $area) {
            $areaNamesById[$area->id->toString()] = $area->name;
        }

        $linkedStaffId = $actor->getLinkedStaffId();
        $matchedStaff = null;
        if ($linkedStaffId !== null && $primarySnapshot !== null) {
            foreach ($primarySnapshot->staffMembers as $member) {
                if ($member->id->equals($linkedStaffId)) {
                    $matchedStaff = $member;
                    break;
                }
            }
        }

        $canManageRequests = !$isPersonalHomeOnly && $actor->hasEffectivePermission(Permission::AbsenceRequestManage);
        $canManageShiftChanges = !$isPersonalHomeOnly && $actor->hasEffectivePermission(Permission::ScheduleEdit);
        $canViewSensitiveStaff = !$isPersonalHomeOnly && $actor->hasEffectivePermission(Permission::StaffViewSensitiveData);
        $hasManagementSection = $canManageShiftChanges || $canManageRequests || $canViewSensitiveStaff;
        $canViewTimeTrackingAlerts = $hasManagementSection
            && $timeTrackingEnabled
            && $actor->hasEffectivePermission(Permission::TimeTrackingViewAll);
        $includeEmployeeLivePresence = $matchedStaff !== null
            && !$hasManagementSection
            && $timeTrackingEnabled
            && $facility->employeesCanViewLivePresence;

        $forEmployeeStaffId = $matchedStaff?->id;
        $allowedAreaIdsForChanges = $actor->highestRole() === UserRole::Planer
            ? $actor->getAllowedAreaIds()
            : [];

        $timeTrackingSummary = ($forEmployeeStaffId !== null || $canViewTimeTrackingAlerts)
            ? $this->timeTrackingDashboardProvider->summarizeForFacility(
                facilityId: $facility->id,
                today: $today,
                forEmployeeStaffId: $forEmployeeStaffId,
                includeManagementMetrics: $canViewTimeTrackingAlerts || $includeEmployeeLivePresence,
                workspaceSnapshot: $primarySnapshot,
            )
            : TimeTrackingDashboardSummary::empty();

        $absenceRequestsSummary = ($forEmployeeStaffId !== null || $canManageRequests)
            ? $this->absenceRequestsDashboardProvider->summarizeForFacility(
                facilityId: $facility->id,
                forEmployeeStaffId: $forEmployeeStaffId,
                includeManagementMetrics: $canManageRequests,
                referenceDate: $today,
            )
            : AbsenceRequestsDashboardSummary::empty();

        $shiftChangeSummary = ($forEmployeeStaffId !== null || $canManageShiftChanges)
            ? $this->shiftChangeDashboardProvider->summarizeForFacility(
                facilityId: $facility->id,
                forEmployeeStaffId: $forEmployeeStaffId,
                allowedAreaIds: $allowedAreaIdsForChanges,
                includeManagementMetrics: $canManageShiftChanges,
                referenceDate: $today,
            )
            : ShiftChangeDashboardSummary::empty();

        $employeeSection = null;
        if ($matchedStaff !== null) {
            $publishedOnlyForEmployee = $actor->highestRole() === UserRole::Mitarbeiter
                || !$this->accessPolicy->canAccessFacility($actor, $facility->id, $facility->carrierId);
            $canViewOwnTimesheet = $this->accessPolicy->canViewTimesheet(
                $actor,
                $facility->id,
                $matchedStaff->id,
                $facility->carrierId,
            );

            $weekMonday = $today->modify(sprintf('-%d days', $todayWeekday - 1));
            $weekSunday = $weekMonday->modify('+6 days');
            $secondments = $this->secondmentLookup?->findActiveForStaffInRange($matchedStaff->id, $weekMonday->format('Y-m-d'), $weekSunday->format('Y-m-d')) ?? [];

            /** @var array<string, string> $facilityNamesById */
            $facilityNamesById = [];
            if ($secondments !== [] && $facility->carrierId !== null) {
                foreach ($this->facilityDirectory->findSummariesByCarrierId($facility->carrierId) as $carrierFacility) {
                    $facilityNamesById[$carrierFacility->id->toString()] = $carrierFacility->name;
                }
            }

            $isScheduledInRoster = $matchedStaff->isScheduledInRoster;

            /** @var list<DashboardDayShiftView> $currentWeekShifts */
            $currentWeekShifts = [];
            $todayShift = null;

            if ($isScheduledInRoster) {
                for ($offset = 0; $offset <= 6; ++$offset) {
                    $dayDate = $weekMonday->modify(sprintf('+%d days', $offset));
                    $dayView = $this->buildEmployeeDayShift(
                        facilityId: $facility->id,
                        snapshotsByYear: $snapshotsByYear,
                        staff: $matchedStaff,
                        date: $dayDate,
                        todayIso: $todayIso,
                        areaNamesById: $areaNamesById,
                        secondments: $secondments,
                        facilityNamesById: $facilityNamesById,
                        approvedSwapLabelsByDateIso: $shiftChangeSummary->employeeApprovedSwapLabelsByDateIso,
                        publishedOnly: $publishedOnlyForEmployee,
                    );

                    if ($dayDate->format('Y-m-d') === $todayIso && !$isWeekend) {
                        $todayShift = $dayView;
                    }

                    if ($offset <= 4 || $dayView->hasShiftBlocks() || $dayView->dayNote !== null || $dayView->hasHighlights()) {
                        $currentWeekShifts[] = $dayView;
                    }
                }
            }

            $eesReminders = $this->buildEesReminders(
                actor: $actor,
                facility: $facility,
                staff: $matchedStaff,
                areas: $areas,
                snapshotsByYear: $snapshotsByYear,
                today: $today,
                isDirty: $isDirty,
                canViewOwnTimesheet: $canViewOwnTimesheet,
            );

            [$openRequests, $recentDecidedRequests] = $this->buildOwnRequestItems(
                facilityId: $facility->id->toString(),
                absenceSummary: $absenceRequestsSummary,
                shiftChangeSummary: $shiftChangeSummary,
            );

            $myScheduleRouteName = $actor->highestRole() === UserRole::Mitarbeiter
                ? 'app_schedule_index'
                : 'app_schedule_week';
            $myScheduleRouteParams = $actor->highestRole() === UserRole::Mitarbeiter
                ? ['facilityId' => $facility->id->toString()]
                : [
                    'facilityId' => $facility->id->toString(),
                    'year' => $todayIsoWeek->year,
                    'week' => $todayIsoWeek->week,
                    'view' => 'personal',
                    'staff' => $matchedStaff->id->toString(),
                ];

            $employeeAreaName = $matchedStaff->areaId !== null
                ? ($areaNamesById[$matchedStaff->areaId->toString()] ?? null)
                : null;

            $employeeLivePresence = null;
            if ($includeEmployeeLivePresence) {
                $employeeTodaySnapshot = $this->resolveSnapshotForYear(
                    facilityId: $facility->id,
                    snapshotsByYear: $snapshotsByYear,
                    year: $todayIsoWeek->year,
                ) ?? $primarySnapshot;
                $employeeLivePresence = $this->buildEmployeeLivePresence(
                    snapshot: $employeeTodaySnapshot,
                    areaNamesById: $areaNamesById,
                    todayIso: $todayIso,
                    todayStaffPresences: $timeTrackingSummary->todayStaffPresences,
                );
            }

            $employeeSection = new DashboardEmployeeSectionView(
                staffId: $matchedStaff->id->toString(),
                staffDisplayName: $matchedStaff->displayName,
                areaName: $employeeAreaName,
                todayShift: $todayShift,
                currentWeekShifts: $currentWeekShifts,
                todayPunchStatus: $timeTrackingEnabled ? $timeTrackingSummary->employeeTodayStatus : null,
                pendingEditConfirmationsCount: $timeTrackingEnabled ? $timeTrackingSummary->employeePendingEditConfirmationsCount : 0,
                disputedEditsCount: $timeTrackingEnabled ? $timeTrackingSummary->employeeDisputedEditsCount : 0,
                incomingSwapsAwaitingConsentCount: $shiftChangeSummary->employeeIncomingSwapsAwaitingConsentCount,
                openOwnSwapProposalsCount: $shiftChangeSummary->employeeOpenOwnProposalsCount,
                pendingAbsenceRequestsCount: $absenceRequestsSummary->employeePendingAbsenceRequestsCount,
                pendingTimeCorrectionRequestsCount: $absenceRequestsSummary->employeePendingTimeCorrectionRequestsCount,
                canClockOwn: $timeTrackingEnabled
                    && $this->accessPolicy->canPerformOwnSelfServiceAction($actor, $facility->id, Permission::TimeTrackingClockOwn, $facility->carrierId),
                canSubmitRequests: $this->accessPolicy->canPerformOwnSelfServiceAction($actor, $facility->id, Permission::AbsenceRequestSubmitOwn, $facility->carrierId),
                canSubmitDayEvents: $this->accessPolicy->canPerformOwnSelfServiceAction($actor, $facility->id, Permission::DayEventSubmitOwn, $facility->carrierId),
                canViewOwnTimesheet: $canViewOwnTimesheet,
                openPastPunches: $timeTrackingEnabled ? $timeTrackingSummary->employeeOpenPastPunches : [],
                isScheduledInRoster: $isScheduledInRoster,
                pendingRemoteWorkRequestsCount: $absenceRequestsSummary->employeePendingRemoteWorkRequestsCount,
                eesReminders: $eesReminders,
                openRequests: $openRequests,
                recentDecidedRequests: $recentDecidedRequests,
                myScheduleRouteName: $myScheduleRouteName,
                myScheduleRouteParams: $myScheduleRouteParams,
                livePresence: $employeeLivePresence,
                pendingAbsenceConfirmationsCount: $absenceRequestsSummary->employeePendingAbsenceConfirmationsCount,
            );
        }

        $managementSection = null;
        if ($hasManagementSection) {
            $quickStart = $primarySnapshot !== null
                ? $this->buildQuickStart($actor, $facility->id->toString(), $primarySnapshot, $areas)
                : null;

            $expiringCertificates = ($canViewSensitiveStaff && $primarySnapshot !== null)
                ? $this->collectExpiringCertificates($primarySnapshot, $today)
                : [];

            $todaySnapshot = $this->resolveSnapshotForYear(
                facilityId: $facility->id,
                snapshotsByYear: $snapshotsByYear,
                year: $todayIsoWeek->year,
            ) ?? $primarySnapshot;

            $teamToday = null;
            if (!$isWeekend && $todaySnapshot !== null) {
                $teamToday = $this->buildTeamTodaySnapshot(
                    actor: $actor,
                    snapshot: $todaySnapshot,
                    today: $today,
                    todayIsoWeek: $todayIsoWeek,
                    todayWeekday: $todayWeekday,
                );
            }

            $livePresence = $todaySnapshot !== null
                ? $this->buildLivePresence(
                    actor: $actor,
                    snapshot: $todaySnapshot,
                    areaNamesById: $areaNamesById,
                    today: $today,
                    todayIsoWeek: $todayIsoWeek,
                    todayWeekday: $todayWeekday,
                    timeTrackingEnabled: $timeTrackingEnabled && $canViewTimeTrackingAlerts,
                    todayStaffPresences: $canViewTimeTrackingAlerts ? $timeTrackingSummary->todayStaffPresences : [],
                )
                : null;

            $managementSection = new DashboardManagementSectionView(
                quickStart: $quickStart,
                canManageRequests: $canManageRequests,
                pendingAbsenceRequestsCount: $canManageRequests ? $absenceRequestsSummary->managementPendingAbsenceRequestsCount : 0,
                pendingTimeCorrectionRequestsCount: $canManageRequests ? $absenceRequestsSummary->managementPendingTimeCorrectionRequestsCount : 0,
                canManageShiftChanges: $canManageShiftChanges,
                pendingShiftChangesCount: $canManageShiftChanges ? $shiftChangeSummary->managementPendingProposalsCount : 0,
                canViewTimeTrackingAlerts: $canViewTimeTrackingAlerts,
                activeTimeTrackingAlertsCount: $canViewTimeTrackingAlerts ? $timeTrackingSummary->activeManagementAlertsCount : 0,
                pendingTimeEditConfirmationsTotal: $canViewTimeTrackingAlerts ? $timeTrackingSummary->pendingEmployeeConfirmationsTotal : 0,
                disputedTimeEditsTotal: $canViewTimeTrackingAlerts ? $timeTrackingSummary->disputedEditsTotal : 0,
                canViewExpiringCertificates: $canViewSensitiveStaff,
                expiringCertificates: $expiringCertificates,
                teamToday: $teamToday,
                openPastPunchesTotal: $canViewTimeTrackingAlerts ? $timeTrackingSummary->openPastPunchesTotal : 0,
                livePresence: $livePresence,
            );
        }

        return new FacilityDashboardView(
            facilityId: $facility->id->toString(),
            facilityName: $facility->name,
            facilityTypeLabel: $facility->typeLabel,
            planningYear: $facility->planningYear,
            workspaceLoaded: $workspaceLoaded,
            isDirty: $isDirty,
            timeTrackingEnabled: $timeTrackingEnabled,
            todayIso: $todayIso,
            todayLabel: sprintf('%s, %s', self::WEEKDAY_LONG[$todayWeekday], $today->format('d.m.Y')),
            currentIsoYear: $todayIsoWeek->year,
            currentIsoWeek: $todayIsoWeek->week,
            isWeekend: $isWeekend,
            actorDisplayName: $actor->getDisplayName(),
            actorRoleLabel: $actor->highestRole()->label(),
            employeeSection: $employeeSection,
            managementSection: $managementSection,
        );
    }

    /**
     * @param list<FacilityAreaSummary>      $areas
     * @param array<int, ?WorkspaceSnapshot> $snapshotsByYear
     *
     * @return list<DashboardEesReminderItemView>
     */
    private function buildEesReminders(
        AuthenticatedActorInterface $actor,
        FacilitySummary $facility,
        StaffMemberRecord $staff,
        array $areas,
        array &$snapshotsByYear,
        \DateTimeImmutable $today,
        bool $isDirty,
        bool $canViewOwnTimesheet,
    ): array {
        if (!$facility->timeTrackingEnabled || !$canViewOwnTimesheet || $this->signatureRepository === null) {
            return [];
        }

        $firstOfCurrentMonth = new \DateTimeImmutable($today->format('Y-m-01').' 00:00:00', $today->getTimezone());
        $enabledFromDate = $facility->timeTrackingEnabledFrom?->setTime(0, 0, 0);

        /** @var list<array{year: int, month: int}> $candidateMonths */
        $candidateMonths = [];
        for ($i = 1; $i <= self::EES_REMINDER_LOOKBACK_MONTHS; ++$i) {
            $monthStart = $firstOfCurrentMonth->modify(sprintf('-%d months', $i));
            $monthEnd = $monthStart->modify('last day of this month');
            $year = (int) $monthStart->format('Y');
            $month = (int) $monthStart->format('n');

            if ($enabledFromDate !== null && $monthEnd < $enabledFromDate) {
                continue;
            }
            if ($staff->entryDate !== null && $monthEnd->format('Y-m-d') < $staff->entryDate) {
                continue;
            }
            if ($staff->exitDate !== null && $monthStart->format('Y-m-d') > $staff->exitDate) {
                continue;
            }

            $snapshot = $this->resolveSnapshotForYear($facility->id, $snapshotsByYear, $year);
            if ($snapshot === null) {
                continue;
            }

            $candidateMonths[] = ['year' => $year, 'month' => $month];
        }

        if ($candidateMonths === []) {
            return [];
        }

        $activeSignaturesByMonth = $this->signatureRepository->findActiveForStaffMonths(
            facilityId: $facility->id,
            staffId: $staff->id,
            yearMonths: $candidateMonths,
        );

        /** @var list<DashboardEesReminderItemView> $reminders */
        $reminders = [];
        /** @var array<string, WorkspaceAnnualProjection> $projectionsByPeriodStart */
        $projectionsByPeriodStart = [];
        $carrierLoaded = false;
        $carrier = null;
        $openByFacilityLoaded = false;
        $openByFacility = [];
        $openPastPunchDatesByStaff = [];

        foreach ($candidateMonths as $candidate) {
            $year = $candidate['year'];
            $month = $candidate['month'];
            $ymKey = sprintf('%04d-%02d', $year, $month);
            $monthLabel = sprintf('%s %d', self::MONTH_NAMES[$month], $year);
            $activeSignature = $activeSignaturesByMonth[$ymKey] ?? null;

            if ($activeSignature === null) {
                $reminders[] = new DashboardEesReminderItemView(
                    year: $year,
                    month: $month,
                    monthLabel: $monthLabel,
                    changedAfterSignature: false,
                );
                continue;
            }

            if ($this->timesheetHandler === null || $this->projectionService === null) {
                continue;
            }

            $monthStart = new \DateTimeImmutable(sprintf('%04d-%02d-01 00:00:00', $year, $month), $today->getTimezone());
            $period = $facility->annualSummaryCutoffDate->resolvePeriodForDate($monthStart);
            $periodKey = $period->startIso();

            if (!isset($projectionsByPeriodStart[$periodKey])) {
                $primaryYearSnapshot = $this->resolveSnapshotForYear($facility->id, $snapshotsByYear, $period->endYear)
                    ?? $this->resolveSnapshotForYear($facility->id, $snapshotsByYear, $year);
                if ($primaryYearSnapshot === null) {
                    continue;
                }

                /** @var array<int, WorkspaceSnapshot> $periodSnapshots */
                $periodSnapshots = [];
                foreach ($period->involvedCalendarYears() as $calYear) {
                    $calSnap = $this->resolveSnapshotForYear($facility->id, $snapshotsByYear, $calYear);
                    if ($calSnap !== null) {
                        $periodSnapshots[$calYear] = $calSnap;
                    }
                }
                foreach ([IsoWeek::fromDate($period->startDate)->year, IsoWeek::fromDate($period->endDate)->year] as $boundaryYear) {
                    if (!isset($periodSnapshots[$boundaryYear])) {
                        $boundarySnap = $this->resolveSnapshotForYear($facility->id, $snapshotsByYear, $boundaryYear);
                        if ($boundarySnap !== null) {
                            $periodSnapshots[$boundaryYear] = $boundarySnap;
                        }
                    }
                }

                if (!$openByFacilityLoaded) {
                    $openByFacilityLoaded = true;
                    $openByFacility = $this->trackedWorkTimeProvider?->findOpenBeforeDateForFacility($facility->id, $today, $this->clock->now()) ?? [];
                    foreach ($openByFacility as $staffIdKey => $openDatesMap) {
                        foreach ($openDatesMap as $openIsoDate => $_openSummary) {
                            $openPastPunchDatesByStaff[$staffIdKey][$openIsoDate] = true;
                        }
                    }
                }

                $scheduleCodeCatalog = $facility->effectiveScheduleCodeCatalog($primaryYearSnapshot->scheduleCodeTemplates);
                $lastCompletedDay = $today->modify('first day of this month')->modify('-1 day')->setTime(0, 0, 0);
                $projectionsByPeriodStart[$periodKey] = $this->projectionService->projectPeriod(
                    period: $period,
                    primarySnapshot: $primaryYearSnapshot,
                    snapshotsByYear: $periodSnapshots,
                    areasOverride: $areas,
                    useTrackedTime: true,
                    publishedOnly: true,
                    scheduleCodeCatalog: $scheduleCodeCatalog,
                    timeTrackingEnabled: $facility->timeTrackingEnabled,
                    timeTrackingEnabledFrom: $facility->timeTrackingEnabledFrom,
                    today: $today,
                    openPastPunchDatesByStaff: $openPastPunchDatesByStaff,
                    projectUntilDate: $lastCompletedDay,
                );
            }

            $projection = $projectionsByPeriodStart[$periodKey];
            $employeeProjection = $projection->findEmployee($staff->id);
            if ($employeeProjection === null) {
                continue;
            }

            if (!$carrierLoaded) {
                $carrierLoaded = true;
                $carrier = $facility->carrierId !== null
                    ? $this->carrierDirectory?->findById($facility->carrierId)
                    : null;
            }

            $primaryYearSnapshot = $this->resolveSnapshotForYear($facility->id, $snapshotsByYear, $period->endYear)
                ?? $this->resolveSnapshotForYear($facility->id, $snapshotsByYear, $year);
            $scheduleCodeCatalog = $facility->effectiveScheduleCodeCatalog(
                $primaryYearSnapshot->scheduleCodeTemplates ?? [],
            );
            $activeCatalog = AbsenceCodeCatalog::withScheduleCodeCatalog($scheduleCodeCatalog);

            $timesheetView = $this->timesheetHandler->buildEmployeeView(
                facility: $facility,
                employee: $employeeProjection,
                period: $period,
                year: $year,
                month: $month,
                today: $today,
                isDirty: $isDirty,
                useTrackedTime: true,
                actor: $actor,
                activeCatalog: $activeCatalog,
                openPastPunchesByDate: $openByFacility[$staff->id->toString()] ?? [],
                activeSignatureOverride: $activeSignature,
                hasActiveSignatureOverride: true,
                carrierOverride: $carrier,
                hasCarrierOverride: true,
            );

            if ($timesheetView->signatureSummary?->status === TimesheetSignatureStatus::ChangedAfterSignature) {
                $reminders[] = new DashboardEesReminderItemView(
                    year: $year,
                    month: $month,
                    monthLabel: $monthLabel,
                    changedAfterSignature: true,
                );
            }
        }

        return $reminders;
    }

    /**
     * @return array{0: list<DashboardOwnRequestItemView>, 1: list<DashboardOwnRequestItemView>}
     */
    private function buildOwnRequestItems(
        string $facilityId,
        AbsenceRequestsDashboardSummary $absenceSummary,
        ShiftChangeDashboardSummary $shiftChangeSummary,
    ): array {
        /** @var list<array{sort: string, view: DashboardOwnRequestItemView}> $openCombined */
        $openCombined = [];
        foreach ($absenceSummary->employeeOpenRequests as $item) {
            [$routeName, $routeParams] = $this->routeForAbsenceKind($facilityId, $item->kind);
            $openCombined[] = [
                'sort' => $item->sortTimestampIso,
                'view' => new DashboardOwnRequestItemView(
                    typeLabel: $item->typeLabel,
                    dateLabel: $item->dateLabel,
                    statusLabel: $item->statusLabel,
                    statusBadgeClass: $item->statusKey === 'cancellation_requested' ? 'badge-warning' : 'badge-muted',
                    routeName: $routeName,
                    routeParams: $routeParams,
                ),
            ];
        }
        foreach ($shiftChangeSummary->employeeOpenItems as $item) {
            $openCombined[] = [
                'sort' => $item->sortTimestampIso,
                'view' => new DashboardOwnRequestItemView(
                    typeLabel: $item->typeLabel,
                    dateLabel: $item->dateLabel,
                    statusLabel: $item->statusLabel,
                    statusBadgeClass: $item->statusKey === 'pending_partner' ? 'badge-warning' : 'badge-muted',
                    routeName: 'app_schedule_changes',
                    routeParams: ['facilityId' => $facilityId],
                ),
            ];
        }

        usort($openCombined, static fn (array $a, array $b): int => strcmp($b['sort'], $a['sort']));
        $openViews = array_map(
            static fn (array $entry): DashboardOwnRequestItemView => $entry['view'],
            array_slice($openCombined, 0, self::MAX_OWN_REQUEST_ITEMS),
        );

        /** @var list<array{sort: string, view: DashboardOwnRequestItemView}> $decidedCombined */
        $decidedCombined = [];
        foreach ($absenceSummary->employeeRecentDecidedRequests as $item) {
            [$routeName, $routeParams] = $this->routeForAbsenceKind($facilityId, $item->kind);
            $decidedCombined[] = [
                'sort' => $item->sortTimestampIso,
                'view' => new DashboardOwnRequestItemView(
                    typeLabel: $item->typeLabel,
                    dateLabel: $item->dateLabel,
                    statusLabel: $item->statusLabel,
                    statusBadgeClass: $item->statusKey === 'approved' ? 'badge-success-soft' : 'badge-danger-soft',
                    routeName: $routeName,
                    routeParams: $routeParams,
                ),
            ];
        }
        foreach ($shiftChangeSummary->employeeRecentDecidedItems as $item) {
            $decidedCombined[] = [
                'sort' => $item->sortTimestampIso,
                'view' => new DashboardOwnRequestItemView(
                    typeLabel: $item->typeLabel,
                    dateLabel: $item->dateLabel,
                    statusLabel: $item->statusLabel,
                    statusBadgeClass: $item->statusKey === 'approved' ? 'badge-success-soft' : 'badge-danger-soft',
                    routeName: 'app_schedule_changes',
                    routeParams: ['facilityId' => $facilityId],
                ),
            ];
        }

        usort($decidedCombined, static fn (array $a, array $b): int => strcmp($b['sort'], $a['sort']));
        $decidedViews = array_map(
            static fn (array $entry): DashboardOwnRequestItemView => $entry['view'],
            array_slice($decidedCombined, 0, self::MAX_OWN_REQUEST_ITEMS),
        );

        return [$openViews, $decidedViews];
    }

    /**
     * @return array{0: string, 1: array<string, string|int>}
     */
    private function routeForAbsenceKind(string $facilityId, string $kind): array
    {
        return match ($kind) {
            'time_correction' => ['app_schedule_changes', ['facilityId' => $facilityId, '_fragment' => 'own-time-corrections']],
            'remote_work' => ['app_time_tracking_dashboard', ['facilityId' => $facilityId]],
            default => ['app_absence_requests_hub', ['facilityId' => $facilityId, 'tab' => 'requests']],
        };
    }

    /**
     * @param array<int, ?WorkspaceSnapshot> $snapshotsByYear
     * @param array<string, string>          $areaNamesById
     * @param list<StaffSecondmentRecord>    $secondments
     * @param array<string, string>          $facilityNamesById
     * @param array<string, string>          $approvedSwapLabelsByDateIso
     */
    private function buildEmployeeDayShift(
        FacilityId $facilityId,
        array &$snapshotsByYear,
        StaffMemberRecord $staff,
        \DateTimeImmutable $date,
        string $todayIso,
        array $areaNamesById,
        array $secondments,
        array $facilityNamesById,
        array $approvedSwapLabelsByDateIso,
        bool $publishedOnly = false,
    ): DashboardDayShiftView {
        $dateIso = $date->format('Y-m-d');
        $isoWeek = IsoWeek::fromDate($date);
        $weekday = (int) $date->format('N');
        $snapshot = $this->resolveSnapshotForYear($facilityId, $snapshotsByYear, $isoWeek->year);

        $rawWeekRecord = $snapshot !== null ? $this->findWeekRecord($snapshot, $isoWeek->week) : null;
        $weekRecord = $publishedOnly ? $rawWeekRecord?->publishedAsWeekRecord() : $rawWeekRecord;
        $facilityDayNotice = $this->normalizeOptionalText($weekRecord->facilityDayNotices[$weekday] ?? null);
        $isFacilityHoliday = $this->absenceCatalog->isFacilityFreeDay($facilityDayNotice);

        $entry = $weekRecord !== null ? $this->findEmployeeDayEntry($weekRecord, $staff->id, $weekday) : null;

        $events = [];
        $areaOverrideLabel = null;
        if ($entry !== null) {
            foreach ($entry->dayEvents as $event) {
                $targetAreaName = $event->targetAreaId !== null
                    ? ($areaNamesById[$event->targetAreaId->toString()] ?? null)
                    : null;

                if (
                    $areaOverrideLabel === null
                    && $event->targetAreaId !== null
                    && ($staff->areaId === null || !$event->targetAreaId->equals($staff->areaId))
                ) {
                    $areaOverrideLabel = $targetAreaName ?? 'Anderer Bereich';
                }

                $events[] = new DashboardDayEventView(
                    code: $event->code,
                    title: $event->title,
                    timeRange: $event->timeRangeFormatted(),
                    targetAreaName: $targetAreaName,
                    note: $event->note,
                    privateNote: $event->privateNote,
                );
            }
        }

        $secondmentLabel = null;
        foreach ($secondments as $secondment) {
            if (!$secondment->coversDate($dateIso)) {
                continue;
            }
            $targetFacilityName = $facilityNamesById[$secondment->targetFacilityId] ?? 'Andere Einrichtung';
            $secondmentLabel = $targetFacilityName;
            if (
                $areaOverrideLabel === null
                && $secondment->targetAreaId !== null
                && ($staff->areaId === null || $staff->areaId->toString() !== $secondment->targetAreaId)
                && isset($areaNamesById[$secondment->targetAreaId])
            ) {
                $areaOverrideLabel = $areaNamesById[$secondment->targetAreaId];
            }
            break;
        }

        return new DashboardDayShiftView(
            dateIso: $dateIso,
            dateLabel: sprintf('%s, %s', self::WEEKDAY_SHORT[$weekday], $date->format('d.m.')),
            weekdayLabel: self::WEEKDAY_LONG[$weekday],
            isoYear: $isoWeek->year,
            isoWeek: $isoWeek->week,
            block1Formatted: $this->formatBlock($entry?->block1),
            block2Formatted: $this->formatBlock($entry?->block2),
            dayNote: $this->normalizeOptionalText($entry?->dayNote),
            facilityDayNotice: $facilityDayNotice,
            isFacilityHoliday: $isFacilityHoliday,
            dayEvents: $events,
            isToday: $dateIso === $todayIso,
            areaOverrideLabel: $areaOverrideLabel,
            secondmentLabel: $secondmentLabel,
            shiftChangeLabel: $approvedSwapLabelsByDateIso[$dateIso] ?? null,
        );
    }

    /**
     * @param list<FacilityAreaSummary> $areas
     */
    private function buildQuickStart(
        AuthenticatedActorInterface $actor,
        string $facilityId,
        WorkspaceSnapshot $snapshot,
        array $areas,
    ): ?DashboardQuickStartView {
        $hasAreas = $areas !== [];
        $hasStaff = $snapshot->staffMembers !== [];
        $hasStaffingRules = $snapshot->automationConfig !== null
            && $snapshot->automationConfig->staffingRules !== [];
        $hasPlannedWeek = $this->hasAnyPlannedShiftEntry($snapshot);

        $canManageAreas = $actor->hasEffectivePermission(Permission::FacilityManageSettings);
        $canAccessStaffStep = $hasStaff
            ? $actor->hasEffectivePermission(Permission::StaffViewPlanningData)
            : $actor->hasEffectivePermission(Permission::StaffCreate);
        $canAccessAutomation = $actor->hasEffectivePermission(Permission::ScheduleEdit)
            || $actor->hasEffectivePermission(Permission::ScheduleViewSensitive);
        $canAccessSchedule = $actor->hasEffectivePermission(Permission::ScheduleViewPublic);

        $steps = [
            new DashboardQuickStartStepView(
                key: 'areas',
                title: 'Bereiche / Etagen anlegen',
                description: 'Legen Sie Gruppen, Etagen oder Funktionsbereiche Ihrer Einrichtung fest.',
                completed: $hasAreas,
                routeName: $canManageAreas ? 'app_facility_settings' : null,
                routeParams: $canManageAreas ? ['id' => $facilityId, '_fragment' => 'tab-bereiche'] : [],
                ctaLabel: $canManageAreas ? 'Bereiche verwalten' : null,
            ),
            new DashboardQuickStartStepView(
                key: 'staff',
                title: 'Mitarbeitende erfassen',
                description: 'Hinterlegen Sie Stammdaten, Vertragsstunden, Qualifikationen und Startkonten.',
                completed: $hasStaff,
                routeName: $canAccessStaffStep ? ($hasStaff ? 'app_staff_index' : 'app_staff_create') : null,
                routeParams: $canAccessStaffStep ? ['id' => $facilityId] : [],
                ctaLabel: $canAccessStaffStep ? ($hasStaff ? 'Mitarbeitende oeffnen' : 'Ersten Mitarbeitenden anlegen') : null,
            ),
            new DashboardQuickStartStepView(
                key: 'automation',
                title: 'Schichttypen & Besetzungsregeln pruefen',
                description: 'Definieren Sie Besetzungsregeln fuer Live-Warnungen und den Auto-Planer.',
                completed: $hasStaffingRules,
                routeName: $canAccessAutomation ? 'app_automation_index' : null,
                routeParams: $canAccessAutomation ? ['facilityId' => $facilityId] : [],
                ctaLabel: $canAccessAutomation ? 'Regeln konfigurieren' : null,
            ),
            new DashboardQuickStartStepView(
                key: 'schedule',
                title: 'Erste Kalenderwoche planen',
                description: 'Tragen Sie erste Dienste oder Abwesenheiten im Wochenplan ein.',
                completed: $hasPlannedWeek,
                routeName: $canAccessSchedule ? 'app_schedule_index' : null,
                routeParams: $canAccessSchedule ? ['facilityId' => $facilityId] : [],
                ctaLabel: $canAccessSchedule ? 'Wochenplan oeffnen' : null,
            ),
        ];

        $completedCount = 0;
        foreach ($steps as $step) {
            if ($step->completed) {
                ++$completedCount;
            }
        }

        if ($completedCount === count($steps)) {
            return null;
        }

        return new DashboardQuickStartView(
            completedCount: $completedCount,
            totalCount: count($steps),
            steps: $steps,
        );
    }

    /**
     * @param array<string, string>        $areaNamesById
     * @param list<LiveStaffPresenceEntry> $todayStaffPresences
     */
    private function buildLivePresence(
        AuthenticatedActorInterface $actor,
        WorkspaceSnapshot $snapshot,
        array $areaNamesById,
        \DateTimeImmutable $today,
        IsoWeek $todayIsoWeek,
        int $todayWeekday,
        bool $timeTrackingEnabled,
        array $todayStaffPresences,
    ): DashboardLivePresenceView {
        $allowedAreaIds = $actor->highestRole() === UserRole::Planer ? $actor->getAllowedAreaIds() : [];
        $isAreaScoped = $allowedAreaIds !== [];

        /** @var array<string, LiveStaffPresenceEntry> $presenceByStaffId */
        $presenceByStaffId = [];
        foreach ($todayStaffPresences as $presence) {
            $presenceByStaffId[$presence->staffId] = $presence;
        }

        $weekRecord = $this->findWeekRecord($snapshot, $todayIsoWeek->week);
        $facilityDayNotice = $this->normalizeOptionalText($weekRecord->facilityDayNotices[$todayWeekday] ?? null);
        $isFacilityHoliday = $this->absenceCatalog->isFacilityFreeDay($facilityDayNotice);
        $todayIso = $today->format('Y-m-d');

        /** @var list<DashboardLivePresencePersonView> $workingStaff */
        $workingStaff = [];
        /** @var list<DashboardLivePresencePersonView> $onBreakStaff */
        $onBreakStaff = [];
        /** @var list<DashboardLivePresenceSimpleView> $plannedNotClockedInStaff */
        $plannedNotClockedInStaff = [];
        /** @var list<DashboardLivePresenceSimpleView> $absentStaff */
        $absentStaff = [];
        $checkedOutCount = 0;

        foreach ($snapshot->staffMembers as $member) {
            if (!$member->isActive) {
                continue;
            }
            if ($member->entryDate !== null && $todayIso < $member->entryDate) {
                continue;
            }
            if ($member->exitDate !== null && $todayIso > $member->exitDate) {
                continue;
            }
            if ($isAreaScoped && !$this->isStaffInAllowedAreas($member, $allowedAreaIds)) {
                continue;
            }

            $staffIdStr = $member->id->toString();
            $areaName = $member->areaId !== null ? ($areaNamesById[$member->areaId->toString()] ?? null) : null;
            $presence = $timeTrackingEnabled ? ($presenceByStaffId[$staffIdStr] ?? null) : null;

            if ($presence !== null && $presence->status === DashboardPunchStatus::Working) {
                $workingStaff[] = new DashboardLivePresencePersonView(
                    staffDisplayName: $member->displayName,
                    areaName: $areaName,
                    sinceFormatted: $presence->sinceFormatted,
                    isRemote: $presence->isRemote,
                );
                continue;
            }

            if ($presence !== null && $presence->status === DashboardPunchStatus::OnBreak) {
                $onBreakStaff[] = new DashboardLivePresencePersonView(
                    staffDisplayName: $member->displayName,
                    areaName: $areaName,
                    sinceFormatted: $presence->sinceFormatted,
                    isRemote: $presence->isRemote,
                );
                continue;
            }

            if ($presence !== null && $presence->status === DashboardPunchStatus::CheckedOut) {
                ++$checkedOutCount;
                continue;
            }

            if ($isFacilityHoliday) {
                continue;
            }

            $entry = $weekRecord !== null ? $this->findEmployeeDayEntry($weekRecord, $member->id, $todayWeekday) : null;
            if ($member->isScheduledInRoster && $entry !== null && ($entry->block1 !== null || $entry->block2 !== null)) {
                $plannedNotClockedInStaff[] = new DashboardLivePresenceSimpleView(
                    staffDisplayName: $member->displayName,
                    areaName: $areaName,
                );
                continue;
            }

            if (
                !$this->employmentResolver->isEmployedAndActiveOnDate($member, $today)
                || ($entry !== null && $this->isAbsenceNote($entry->dayNote))
            ) {
                // Strictly DSGVO-neutral: never expose sick-leave codes, notes, or diagnoses.
                $absentStaff[] = new DashboardLivePresenceSimpleView(
                    staffDisplayName: $member->displayName,
                    areaName: $areaName,
                );
            }
        }

        usort($workingStaff, static fn (DashboardLivePresencePersonView $a, DashboardLivePresencePersonView $b): int => self::compareLabels($a->staffDisplayName, $b->staffDisplayName));
        usort($onBreakStaff, static fn (DashboardLivePresencePersonView $a, DashboardLivePresencePersonView $b): int => self::compareLabels($a->staffDisplayName, $b->staffDisplayName));
        usort($plannedNotClockedInStaff, static fn (DashboardLivePresenceSimpleView $a, DashboardLivePresenceSimpleView $b): int => self::compareLabels($a->staffDisplayName, $b->staffDisplayName));
        usort($absentStaff, static fn (DashboardLivePresenceSimpleView $a, DashboardLivePresenceSimpleView $b): int => self::compareLabels($a->staffDisplayName, $b->staffDisplayName));

        return new DashboardLivePresenceView(
            timeTrackingEnabled: $timeTrackingEnabled,
            isAreaScoped: $isAreaScoped,
            workingCount: count($workingStaff),
            onBreakCount: count($onBreakStaff),
            plannedNotClockedInCount: count($plannedNotClockedInStaff),
            checkedOutCount: $checkedOutCount,
            absentCount: count($absentStaff),
            workingStaff: $workingStaff,
            onBreakStaff: $onBreakStaff,
            plannedNotClockedInStaff: $plannedNotClockedInStaff,
            absentStaff: $absentStaff,
        );
    }

    /**
     * Strictly DSGVO-safe employee live-presence projection:
     * lists ONLY currently present staff (Working or OnBreak), never absent/sick/planned/checked-out staff.
     *
     * @param array<string, string>        $areaNamesById
     * @param list<LiveStaffPresenceEntry> $todayStaffPresences
     */
    private function buildEmployeeLivePresence(
        WorkspaceSnapshot $snapshot,
        array $areaNamesById,
        string $todayIso,
        array $todayStaffPresences,
    ): DashboardEmployeeLivePresenceView {
        /** @var array<string, LiveStaffPresenceEntry> $presenceByStaffId */
        $presenceByStaffId = [];
        foreach ($todayStaffPresences as $presence) {
            $presenceByStaffId[$presence->staffId] = $presence;
        }

        /** @var list<DashboardLivePresencePersonView> $workingStaff */
        $workingStaff = [];
        /** @var list<DashboardLivePresencePersonView> $onBreakStaff */
        $onBreakStaff = [];

        foreach ($snapshot->staffMembers as $member) {
            if (!$member->isActive) {
                continue;
            }
            if ($member->entryDate !== null && $todayIso < $member->entryDate) {
                continue;
            }
            if ($member->exitDate !== null && $todayIso > $member->exitDate) {
                continue;
            }

            $presence = $presenceByStaffId[$member->id->toString()] ?? null;
            if ($presence === null) {
                continue;
            }

            $areaName = $member->areaId !== null ? ($areaNamesById[$member->areaId->toString()] ?? null) : null;

            if ($presence->status === DashboardPunchStatus::Working) {
                $workingStaff[] = new DashboardLivePresencePersonView(
                    staffDisplayName: $member->publicScheduleName(),
                    areaName: $areaName,
                    sinceFormatted: null,
                    isRemote: $presence->isRemote,
                );
            } elseif ($presence->status === DashboardPunchStatus::OnBreak) {
                $onBreakStaff[] = new DashboardLivePresencePersonView(
                    staffDisplayName: $member->publicScheduleName(),
                    areaName: $areaName,
                    sinceFormatted: null,
                    isRemote: $presence->isRemote,
                );
            }
        }

        usort($workingStaff, static fn (DashboardLivePresencePersonView $a, DashboardLivePresencePersonView $b): int => self::compareLabels($a->staffDisplayName, $b->staffDisplayName));
        usort($onBreakStaff, static fn (DashboardLivePresencePersonView $a, DashboardLivePresencePersonView $b): int => self::compareLabels($a->staffDisplayName, $b->staffDisplayName));

        return new DashboardEmployeeLivePresenceView(
            workingStaff: $workingStaff,
            onBreakStaff: $onBreakStaff,
        );
    }

    private function hasAnyPlannedShiftEntry(WorkspaceSnapshot $snapshot): bool
    {
        foreach ($snapshot->weeks as $week) {
            foreach ($week->employeeRows as $row) {
                foreach ($row->days as $day) {
                    if ($day->block1 !== null || $day->block2 !== null) {
                        return true;
                    }
                    if ($day->dayNote !== null && trim($day->dayNote) !== '') {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * @return list<DashboardExpiringCertificateView>
     */
    private function collectExpiringCertificates(
        WorkspaceSnapshot $snapshot,
        \DateTimeImmutable $today,
    ): array {
        $items = [];

        foreach ($snapshot->staffMembers as $member) {
            if (!$member->isActive) {
                continue;
            }

            foreach ($member->kitaRoles as $assignment) {
                if ($assignment->validUntil === null) {
                    continue;
                }

                $isExpired = $assignment->isExpiredOn($today);
                $isExpiringSoon = !$isExpired && $assignment->isExpiringSoonOn($today, self::CERTIFICATE_EXPIRY_WARNING_DAYS);

                if (!$isExpired && !$isExpiringSoon) {
                    continue;
                }

                $validDate = \DateTimeImmutable::createFromFormat('!Y-m-d', $assignment->validUntil);
                $validUntilLabel = $validDate !== false ? $validDate->format('d.m.Y') : $assignment->validUntil;

                $items[] = new DashboardExpiringCertificateView(
                    staffId: $member->id->toString(),
                    staffDisplayName: $member->displayName,
                    roleLabel: $assignment->roleLabel,
                    validUntilIso: $assignment->validUntil,
                    validUntilLabel: $validUntilLabel,
                    isExpired: $isExpired,
                );
            }
        }

        usort(
            $items,
            static function (DashboardExpiringCertificateView $a, DashboardExpiringCertificateView $b): int {
                $dateCmp = strcmp($a->validUntilIso, $b->validUntilIso);
                if ($dateCmp !== 0) {
                    return $dateCmp;
                }

                return strcmp($a->staffDisplayName, $b->staffDisplayName);
            },
        );

        return $items;
    }

    private function buildTeamTodaySnapshot(
        AuthenticatedActorInterface $actor,
        WorkspaceSnapshot $snapshot,
        \DateTimeImmutable $today,
        IsoWeek $todayIsoWeek,
        int $todayWeekday,
    ): DashboardTeamTodayView {
        $allowedAreaIds = $actor->highestRole() === UserRole::Planer ? $actor->getAllowedAreaIds() : [];
        $isAreaScoped = $allowedAreaIds !== [];

        $weekRecord = $this->findWeekRecord($snapshot, $todayIsoWeek->week);
        $facilityDayNotice = $this->normalizeOptionalText($weekRecord->facilityDayNotices[$todayWeekday] ?? null);
        $isFacilityHoliday = $this->absenceCatalog->isFacilityFreeDay($facilityDayNotice);

        $todayIso = $today->format('Y-m-d');
        $totalActiveStaff = 0;
        $scheduledOnDuty = 0;
        $absentCount = 0;
        $unplannedCount = 0;

        foreach ($snapshot->staffMembers as $member) {
            if (!$member->isActive) {
                continue;
            }
            if (!$member->isScheduledInRoster) {
                continue;
            }
            if ($member->entryDate !== null && $todayIso < $member->entryDate) {
                continue;
            }
            if ($member->exitDate !== null && $todayIso > $member->exitDate) {
                continue;
            }
            if ($isAreaScoped && !$this->isStaffInAllowedAreas($member, $allowedAreaIds)) {
                continue;
            }

            ++$totalActiveStaff;

            if ($isFacilityHoliday) {
                continue;
            }

            $entry = $weekRecord !== null ? $this->findEmployeeDayEntry($weekRecord, $member->id, $todayWeekday) : null;
            if ($entry !== null && ($entry->block1 !== null || $entry->block2 !== null)) {
                ++$scheduledOnDuty;
                continue;
            }

            if (!$this->employmentResolver->isEmployedAndActiveOnDate($member, $today)) {
                ++$absentCount;
                continue;
            }

            if ($entry !== null && $this->isAbsenceNote($entry->dayNote)) {
                ++$absentCount;
                continue;
            }

            ++$unplannedCount;
        }

        return new DashboardTeamTodayView(
            totalActiveStaffCount: $totalActiveStaff,
            scheduledOnDutyCount: $scheduledOnDuty,
            absentCount: $absentCount,
            unplannedCount: $unplannedCount,
            isAreaScoped: $isAreaScoped,
            facilityDayNotice: $facilityDayNotice,
            isFacilityHoliday: $isFacilityHoliday,
        );
    }

    private function isAbsenceNote(?string $dayNote): bool
    {
        $category = $this->absenceCatalog->classify($dayNote);

        return match ($category) {
            AbsenceCategory::FullPaid,
            AbsenceCategory::PartialQuarter,
            AbsenceCategory::PartialHalf,
            AbsenceCategory::PartialThreeQuarters,
            AbsenceCategory::UnpaidNoTargetReduction,
            AbsenceCategory::NonWorkingDayTargetReduction => true,
            default => false,
        };
    }

    /**
     * @param list<AreaId> $allowedAreaIds
     */
    private function isStaffInAllowedAreas(StaffMemberRecord $staff, array $allowedAreaIds): bool
    {
        if ($staff->areaId === null) {
            return false;
        }

        foreach ($allowedAreaIds as $allowedAreaId) {
            if ($allowedAreaId->equals($staff->areaId)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<int, ?WorkspaceSnapshot> $snapshotsByYear
     */
    private function resolveSnapshotForYear(
        FacilityId $facilityId,
        array &$snapshotsByYear,
        int $year,
    ): ?WorkspaceSnapshot {
        if (array_key_exists($year, $snapshotsByYear)) {
            return $snapshotsByYear[$year];
        }

        $snapshotsByYear[$year] = $this->workspaceRepository->load($facilityId, $year);

        return $snapshotsByYear[$year];
    }

    private function findWeekRecord(WorkspaceSnapshot $snapshot, int $weekNumber): ?WeekScheduleRecord
    {
        foreach ($snapshot->weeks as $week) {
            if ($week->weekNumber === $weekNumber) {
                return $week;
            }
        }

        return null;
    }

    private function findEmployeeDayEntry(
        WeekScheduleRecord $weekRecord,
        StaffId $staffId,
        int $dayOfWeek,
    ): ?DayEntryRecord {
        foreach ($weekRecord->employeeRows as $row) {
            if ($row->staffId->equals($staffId)) {
                return $row->days[$dayOfWeek] ?? null;
            }
        }

        return null;
    }

    private function formatBlock(?ShiftBlockRecord $block): ?string
    {
        if ($block === null) {
            return null;
        }

        return sprintf(
            '%02d:%02d - %02d:%02d',
            $block->startHour,
            $block->startMinute,
            $block->endHour,
            $block->endMinute,
        );
    }

    private function normalizeOptionalText(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }

    private static function compareLabels(string $left, string $right): int
    {
        $normalize = static fn (string $value): string => strtr(
            mb_strtolower(trim($value), 'UTF-8'),
            ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss'],
        );

        $cmp = strcmp($normalize($left), $normalize($right));

        return $cmp !== 0 ? $cmp : strcmp($left, $right);
    }
}
