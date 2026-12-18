<?php

declare(strict_types=1);

namespace App\Reporting\Application\Dashboard;

use App\Contracts\AbsenceRequests\AbsenceRequestsDashboardProviderInterface;
use App\Contracts\AbsenceRequests\AbsenceRequestsDashboardSummary;
use App\Contracts\Facility\FacilityAreaSummary;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilityStorageMode;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\Permission;
use App\Contracts\Security\UserRole;
use App\Contracts\ShiftPlanning\ShiftChangeDashboardProviderInterface;
use App\Contracts\ShiftPlanning\ShiftChangeDashboardSummary;
use App\Contracts\TimeTracking\TimeTrackingDashboardProviderInterface;
use App\Contracts\TimeTracking\TimeTrackingDashboardSummary;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffEmploymentResolver;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\Reporting\Application\ReportingAccessDeniedException;
use App\Reporting\Application\ReportingFacilityNotFoundException;
use App\Reporting\Application\Security\ReportingAccessPolicy;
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
    private const int UPCOMING_WORKDAYS_COUNT = 5;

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
    ) {
    }

    public function handle(BuildFacilityDashboardQuery $query): FacilityDashboardView
    {
        $actor = $query->actor;
        $facility = $this->facilityDirectory->findSummaryById($query->facilityId);

        if (
            !$this->accessPolicy->canAccessFacility($actor, $query->facilityId, $facility?->carrierId)
            || !$actor->hasEffectivePermission(Permission::FacilityView)
        ) {
            throw new ReportingAccessDeniedException('Keine Berechtigung fuer das Einrichtungs-Dashboard.');
        }

        if ($facility === null) {
            throw new ReportingFacilityNotFoundException('Einrichtung wurde nicht gefunden.');
        }

        $today = $this->clock->today()->setTime(0, 0, 0);
        $todayIsoWeek = IsoWeek::fromDate($today);
        $todayWeekday = (int) $today->format('N');
        $isWeekend = $todayWeekday > 5;
        $isFileZipMode = $facility->storageMode === FacilityStorageMode::FileZip;
        $timeTrackingEnabled = $facility->timeTrackingEnabled && !$isFileZipMode;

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

        $canManageRequests = $actor->hasEffectivePermission(Permission::AbsenceRequestManage);
        $canManageShiftChanges = $actor->hasEffectivePermission(Permission::ScheduleEdit);
        $canViewSensitiveStaff = $actor->hasEffectivePermission(Permission::StaffViewSensitiveData);
        $hasManagementSection = $canManageShiftChanges || $canManageRequests || $canViewSensitiveStaff;
        $canViewTimeTrackingAlerts = $hasManagementSection
            && $timeTrackingEnabled
            && $actor->hasEffectivePermission(Permission::TimeTrackingViewAll);

        $forEmployeeStaffId = $matchedStaff?->id;
        $allowedAreaIdsForChanges = $actor->highestRole() === UserRole::Planer
            ? $actor->getAllowedAreaIds()
            : [];

        $timeTrackingSummary = ($forEmployeeStaffId !== null || $canViewTimeTrackingAlerts)
            ? $this->timeTrackingDashboardProvider->summarizeForFacility(
                facilityId: $facility->id,
                today: $today,
                forEmployeeStaffId: $forEmployeeStaffId,
                includeManagementMetrics: $canViewTimeTrackingAlerts,
            )
            : TimeTrackingDashboardSummary::empty();

        $absenceRequestsSummary = ($forEmployeeStaffId !== null || $canManageRequests)
            ? $this->absenceRequestsDashboardProvider->summarizeForFacility(
                facilityId: $facility->id,
                forEmployeeStaffId: $forEmployeeStaffId,
                includeManagementMetrics: $canManageRequests,
            )
            : AbsenceRequestsDashboardSummary::empty();

        $shiftChangeSummary = ($forEmployeeStaffId !== null || $canManageShiftChanges)
            ? $this->shiftChangeDashboardProvider->summarizeForFacility(
                facilityId: $facility->id,
                forEmployeeStaffId: $forEmployeeStaffId,
                allowedAreaIds: $allowedAreaIdsForChanges,
                includeManagementMetrics: $canManageShiftChanges,
            )
            : ShiftChangeDashboardSummary::empty();

        $employeeSection = null;
        if ($matchedStaff !== null) {
            $publishedOnlyForEmployee = $actor->highestRole() === UserRole::Mitarbeiter;
            $todayShift = $isWeekend
                ? null
                : $this->buildEmployeeDayShift(
                    facilityId: $facility->id,
                    storageMode: $facility->storageMode,
                    snapshotsByYear: $snapshotsByYear,
                    staffId: $matchedStaff->id,
                    date: $today,
                    areaNamesById: $areaNamesById,
                    publishedOnly: $publishedOnlyForEmployee,
                );

            $upcomingShifts = [];
            $cursor = $today->modify('+1 day');
            while (count($upcomingShifts) < self::UPCOMING_WORKDAYS_COUNT) {
                if ((int) $cursor->format('N') <= 5) {
                    $upcomingShifts[] = $this->buildEmployeeDayShift(
                        facilityId: $facility->id,
                        storageMode: $facility->storageMode,
                        snapshotsByYear: $snapshotsByYear,
                        staffId: $matchedStaff->id,
                        date: $cursor,
                        areaNamesById: $areaNamesById,
                        publishedOnly: $publishedOnlyForEmployee,
                    );
                }
                $cursor = $cursor->modify('+1 day');
            }

            $employeeAreaName = $matchedStaff->areaId !== null
                ? ($areaNamesById[$matchedStaff->areaId->toString()] ?? null)
                : null;

            $employeeSection = new DashboardEmployeeSectionView(
                staffId: $matchedStaff->id->toString(),
                staffDisplayName: $matchedStaff->displayName,
                areaName: $employeeAreaName,
                todayShift: $todayShift,
                upcomingShifts: $upcomingShifts,
                todayPunchStatus: $timeTrackingEnabled ? $timeTrackingSummary->employeeTodayStatus : null,
                pendingEditConfirmationsCount: $timeTrackingEnabled ? $timeTrackingSummary->employeePendingEditConfirmationsCount : 0,
                disputedEditsCount: $timeTrackingEnabled ? $timeTrackingSummary->employeeDisputedEditsCount : 0,
                incomingSwapsAwaitingConsentCount: !$isFileZipMode ? $shiftChangeSummary->employeeIncomingSwapsAwaitingConsentCount : 0,
                openOwnSwapProposalsCount: !$isFileZipMode ? $shiftChangeSummary->employeeOpenOwnProposalsCount : 0,
                pendingAbsenceRequestsCount: !$isFileZipMode ? $absenceRequestsSummary->employeePendingAbsenceRequestsCount : 0,
                pendingTimeCorrectionRequestsCount: !$isFileZipMode ? $absenceRequestsSummary->employeePendingTimeCorrectionRequestsCount : 0,
                canClockOwn: $timeTrackingEnabled && $actor->hasEffectivePermission(Permission::TimeTrackingClockOwn),
                canSubmitRequests: !$isFileZipMode && $actor->hasEffectivePermission(Permission::AbsenceRequestSubmitOwn),
                canSubmitDayEvents: $actor->hasEffectivePermission(Permission::DayEventSubmitOwn),
                canViewOwnTimesheet: $this->accessPolicy->canViewTimesheet($actor, $facility->id, $matchedStaff->id, $facility->carrierId),
            );
        }

        $managementSection = null;
        if ($hasManagementSection) {
            $quickStart = $primarySnapshot !== null
                ? $this->buildQuickStart($facility->id->toString(), $primarySnapshot, $areas)
                : null;

            $expiringCertificates = ($canViewSensitiveStaff && $primarySnapshot !== null)
                ? $this->collectExpiringCertificates($primarySnapshot, $today)
                : [];

            $teamToday = null;
            if (!$isWeekend) {
                $todaySnapshot = $this->resolveSnapshotForYear(
                    facilityId: $facility->id,
                    storageMode: $facility->storageMode,
                    snapshotsByYear: $snapshotsByYear,
                    year: $todayIsoWeek->year,
                );
                if ($todaySnapshot !== null) {
                    $teamToday = $this->buildTeamTodaySnapshot(
                        actor: $actor,
                        snapshot: $todaySnapshot,
                        today: $today,
                        todayIsoWeek: $todayIsoWeek,
                        todayWeekday: $todayWeekday,
                    );
                }
            }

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
            );
        }

        return new FacilityDashboardView(
            facilityId: $facility->id->toString(),
            facilityName: $facility->name,
            facilityTypeLabel: $facility->typeLabel,
            planningYear: $facility->planningYear,
            storageMode: $facility->storageMode,
            isFileZipMode: $isFileZipMode,
            workspaceLoaded: $workspaceLoaded,
            isDirty: $isDirty,
            timeTrackingEnabled: $timeTrackingEnabled,
            todayIso: $today->format('Y-m-d'),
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
     * @param array<int, ?WorkspaceSnapshot> $snapshotsByYear
     * @param array<string, string>          $areaNamesById
     */
    private function buildEmployeeDayShift(
        FacilityId $facilityId,
        FacilityStorageMode $storageMode,
        array &$snapshotsByYear,
        StaffId $staffId,
        \DateTimeImmutable $date,
        array $areaNamesById,
        bool $publishedOnly = false,
    ): DashboardDayShiftView {
        $isoWeek = IsoWeek::fromDate($date);
        $weekday = (int) $date->format('N');
        $snapshot = $this->resolveSnapshotForYear($facilityId, $storageMode, $snapshotsByYear, $isoWeek->year);

        $rawWeekRecord = $snapshot !== null ? $this->findWeekRecord($snapshot, $isoWeek->week) : null;
        $weekRecord = $publishedOnly ? $rawWeekRecord?->publishedAsWeekRecord() : $rawWeekRecord;
        $facilityDayNotice = $this->normalizeOptionalText($weekRecord->facilityDayNotices[$weekday] ?? null);
        $isFacilityHoliday = $this->absenceCatalog->isFacilityFreeDay($facilityDayNotice);

        $entry = $weekRecord !== null ? $this->findEmployeeDayEntry($weekRecord, $staffId, $weekday) : null;

        $events = [];
        if ($entry !== null) {
            foreach ($entry->dayEvents as $event) {
                $targetAreaName = $event->targetAreaId !== null
                    ? ($areaNamesById[$event->targetAreaId->toString()] ?? null)
                    : null;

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

        return new DashboardDayShiftView(
            dateIso: $date->format('Y-m-d'),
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
        );
    }

    /**
     * @param list<FacilityAreaSummary> $areas
     */
    private function buildQuickStart(
        string $facilityId,
        WorkspaceSnapshot $snapshot,
        array $areas,
    ): ?DashboardQuickStartView {
        $hasAreas = $areas !== [];
        $hasStaff = $snapshot->staffMembers !== [];
        $hasStaffingRules = $snapshot->automationConfig !== null
            && $snapshot->automationConfig->staffingRules !== [];
        $hasPlannedWeek = $this->hasAnyPlannedShiftEntry($snapshot);

        $steps = [
            new DashboardQuickStartStepView(
                key: 'areas',
                title: 'Bereiche / Etagen anlegen',
                description: 'Legen Sie Gruppen, Etagen oder Funktionsbereiche Ihrer Einrichtung fest.',
                completed: $hasAreas,
                routeName: 'app_facility_settings',
                routeParams: ['id' => $facilityId],
                ctaLabel: 'Bereiche verwalten',
            ),
            new DashboardQuickStartStepView(
                key: 'staff',
                title: 'Mitarbeitende erfassen',
                description: 'Hinterlegen Sie Stammdaten, Vertragsstunden, Qualifikationen und Startkonten.',
                completed: $hasStaff,
                routeName: 'app_staff_index',
                routeParams: ['id' => $facilityId],
                ctaLabel: 'Mitarbeitende oeffnen',
            ),
            new DashboardQuickStartStepView(
                key: 'automation',
                title: 'Schichttypen & Besetzungsregeln pruefen',
                description: 'Definieren Sie Besetzungsregeln fuer Live-Warnungen und den Auto-Planer.',
                completed: $hasStaffingRules,
                routeName: 'app_automation_index',
                routeParams: ['facilityId' => $facilityId],
                ctaLabel: 'Regeln konfigurieren',
            ),
            new DashboardQuickStartStepView(
                key: 'schedule',
                title: 'Erste Kalenderwoche planen',
                description: 'Tragen Sie erste Dienste oder Abwesenheiten im Wochenplan ein.',
                completed: $hasPlannedWeek,
                routeName: 'app_schedule_index',
                routeParams: ['facilityId' => $facilityId],
                ctaLabel: 'Wochenplan oeffnen',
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
        FacilityStorageMode $storageMode,
        array &$snapshotsByYear,
        int $year,
    ): ?WorkspaceSnapshot {
        if (array_key_exists($year, $snapshotsByYear)) {
            return $snapshotsByYear[$year];
        }

        if ($storageMode === FacilityStorageMode::FileZip) {
            $snapshotsByYear[$year] = null;

            return null;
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
}
