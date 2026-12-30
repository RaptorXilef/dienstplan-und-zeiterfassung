<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Application\Hub;

use App\AbsenceRequests\Application\AbsenceRequestsAccessDeniedException;
use App\AbsenceRequests\Application\AbsenceRequestsNotFoundException;
use App\AbsenceRequests\Application\AnnualCalendar\BuildAnnualAbsenceCalendarHandler;
use App\AbsenceRequests\Application\AnnualCalendar\BuildAnnualAbsenceCalendarQuery;
use App\AbsenceRequests\Application\Port\AbsenceQuotaRuleRepositoryInterface;
use App\AbsenceRequests\Application\Port\AbsenceRequestRepositoryInterface;
use App\AbsenceRequests\Application\Port\RemoteWorkRequestRepositoryInterface;
use App\AbsenceRequests\Application\Port\SickLeaveRecordRepositoryInterface;
use App\AbsenceRequests\Application\Port\TimeCorrectionRequestRepositoryInterface;
use App\AbsenceRequests\Application\Security\AbsenceRequestsAccessPolicy;
use App\AbsenceRequests\Application\Support\WorkspaceAbsenceSupport;
use App\AbsenceRequests\Domain\AbsenceEmployeeConfirmationStatus;
use App\AbsenceRequests\Domain\AbsenceQuotaEvaluator;
use App\AbsenceRequests\Domain\AbsenceRequestStatus;
use App\AbsenceRequests\Domain\AbsenceRequestType;
use App\AbsenceRequests\Domain\CapacityCalendarDay;
use App\AbsenceRequests\Domain\QuotaRuleDefinition;
use App\AbsenceRequests\Domain\RemoteWorkRequestStatus;
use App\AbsenceRequests\Domain\SickLeaveType;
use App\AbsenceRequests\Domain\TimeCorrectionRequestStatus;
use App\AbsenceRequests\Domain\WorkdayRangeExpander;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\AbsenceQuotaRuleEntity;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\AbsenceRequestEntity;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\RemoteWorkAuthorizationRequestEntity;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\SickLeaveRecordEntity;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\TimeCorrectionRequestEntity;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilitySummary;
use App\Contracts\Identity\FacilityNotificationRecipientLookupInterface;
use App\Contracts\Reporting\StaffBalanceProjectionProviderInterface;
use App\Contracts\Security\LeadApprovalPolicyInterface;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\IsoWeek;
use App\SharedKernel\Domain\ScheduleCodeDefinition;
use App\SharedKernel\Domain\ScheduleCodeEffect;
use App\SharedKernel\Domain\StaffId;
use App\ShiftPlanning\Domain\AbsenceCodeCatalog;
use App\ShiftPlanning\Domain\AnnualCounterType;
use App\ShiftPlanning\Domain\RollingAccountType;

/**
 * @phpstan-import-type CapacityCalendarCell from AbsenceRequestsHubView
 * @phpstan-import-type CapacityCalendarMonth from AbsenceRequestsHubView
 */
final readonly class LoadAbsenceRequestsHubHandler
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
        private AbsenceQuotaRuleRepositoryInterface $quotaRuleRepository,
        private AbsenceRequestRepositoryInterface $absenceRequestRepository,
        private SickLeaveRecordRepositoryInterface $sickLeaveRepository,
        private TimeCorrectionRequestRepositoryInterface $timeCorrectionRepository,
        private WorkspaceAbsenceSupport $workspaceSupport,
        private ClockInterface $clock,
        private ?RemoteWorkRequestRepositoryInterface $remoteWorkRequestRepository = null,
        private WorkdayRangeExpander $rangeExpander = new WorkdayRangeExpander(),
        private AbsenceQuotaEvaluator $quotaEvaluator = new AbsenceQuotaEvaluator(),
        private AbsenceRequestsAccessPolicy $accessPolicy = new AbsenceRequestsAccessPolicy(),
        private ?LeadApprovalPolicyInterface $leadApprovalPolicy = null,
        private ?StaffBalanceProjectionProviderInterface $balanceProjectionProvider = null,
        private ?FacilityNotificationRecipientLookupInterface $recipientLookup = null,
        private ?BuildAnnualAbsenceCalendarHandler $annualCalendarHandler = null,
    ) {
    }

    public function handle(LoadAbsenceRequestsHubQuery $query): AbsenceRequestsHubView
    {
        $facility = $this->facilityDirectory->findSummaryById($query->facilityId);
        if ($facility === null) {
            throw new AbsenceRequestsNotFoundException('Einrichtung wurde nicht gefunden.');
        }

        if (!$this->accessPolicy->canAccessHub($query->actor, $facility)) {
            throw new AbsenceRequestsAccessDeniedException('Kein Zugriff auf Antraege dieser Einrichtung.');
        }

        $canSubmitOwn = $this->accessPolicy->canSubmitOwn($query->actor, $facility);
        $canManageRequests = $this->accessPolicy->canManageRequests($query->actor, $facility);
        $canApproveLeadRequests = $this->accessPolicy->canActAsLeadApprover($query->actor, $facility);
        $canDecideTimeCorrections = $this->accessPolicy->canDecideAnyTimeCorrection($query->actor, $facility);
        $canAccessAnnualCalendar = $this->accessPolicy->canAccessAnnualCalendar($query->actor, $facility);

        if ($query->requestedTab === LoadAbsenceRequestsHubQuery::TAB_CALENDAR && !$canAccessAnnualCalendar) {
            throw new AbsenceRequestsAccessDeniedException('Kein Zugriff auf den Team-Jahreskalender.');
        }

        $activeTab = $this->resolveActiveTab(
            requestedTab: $query->requestedTab,
            canSubmitOwn: $canSubmitOwn,
            canManageRequests: $canManageRequests,
            canApproveLeadRequests: $canApproveLeadRequests,
            canDecideTimeCorrections: $canDecideTimeCorrections,
            canAccessAnnualCalendar: $canAccessAnnualCalendar,
        );

        $today = $this->clock->today();
        $todayIso = $today->format('Y-m-d');
        $currentYear = (int) $today->format('Y');

        $selectedCapacityYear = $this->resolveCapacityYear($currentYear, $query->capacityYear, $query->capacityMonth);
        $capacityFrom = sprintf('%04d-01-01', $selectedCapacityYear);
        $capacityTo = sprintf('%04d-12-31', $selectedCapacityYear);
        $selectedMonth = null;
        $capacityRangeLabel = sprintf('Gesamtjahr %d (01.01.%d - 31.12.%d)', $selectedCapacityYear, $selectedCapacityYear, $selectedCapacityYear);

        $availableCapacityYears = array_values(array_unique([
            $currentYear - 1,
            $currentYear,
            $currentYear + 1,
            $facility->planningYear,
            $selectedCapacityYear - 1,
            $selectedCapacityYear,
            $selectedCapacityYear + 1,
        ]));
        $availableCapacityYears = array_values(array_filter(
            $availableCapacityYears,
            static fn (int $yr): bool => $yr >= WorkspaceSnapshot::MIN_PLANNING_YEAR && $yr <= WorkspaceSnapshot::MAX_PLANNING_YEAR,
        ));
        sort($availableCapacityYears);

        $yearsToLoad = array_values(array_unique(array_merge(
            [$facility->planningYear, $currentYear, $selectedCapacityYear],
            $this->rangeExpander->resolveIsoYears($capacityFrom, $capacityTo),
        )));
        $snapshotsByYear = $this->workspaceSupport->loadSnapshotsForYears($query->facilityId, $yearsToLoad);
        $primarySnapshot = $snapshotsByYear[$selectedCapacityYear] ?? $snapshotsByYear[$facility->planningYear] ?? null;
        $workspaceLoaded = $primarySnapshot !== null;

        /** @var array<string, string> $areaNamesById */
        $areaNamesById = [];
        foreach ($this->facilityDirectory->findAreasByFacilityId($query->facilityId) as $area) {
            $areaNamesById[$area->id->toString()] = $area->name;
        }

        /** @var array<string, StaffMemberRecord> $staffById */
        $staffById = [];
        foreach ($snapshotsByYear as $snapshot) {
            foreach ($snapshot->staffMembers as $member) {
                $staffById[$member->id->toString()] = $member;
            }
        }

        $ownSummary = null;
        $capacityCalendar = [];
        $capacityMonths = [];
        $ownAbsenceRequests = [];
        $ownPendingConfirmationAbsences = [];
        $ownSickLeaves = [];
        $ownTimeCorrectionRequests = [];
        $ownRemoteWorkAllowed = false;
        $hasPendingOwnRemoteWorkRequest = false;
        $ownRemoteWorkRequests = [];

        $linkedStaffId = $query->actor->getLinkedStaffId();
        if ($canSubmitOwn && $linkedStaffId !== null && $activeTab !== LoadAbsenceRequestsHubQuery::TAB_CALENDAR) {
            $ownStaff = $staffById[$linkedStaffId->toString()] ?? null;
            $ownRemoteWorkAllowed = $ownStaff !== null && $ownStaff->remoteWorkAllowed;
            $ownAreaName = $ownStaff?->areaId !== null
                ? ($areaNamesById[$ownStaff->areaId->toString()] ?? null)
                : null;

            $ownRequestEntities = $this->absenceRequestRepository->findByFacilityAndStaff($query->facilityId, $linkedStaffId);
            $ownSickEntities = $this->sickLeaveRepository->findByFacilityAndStaff($query->facilityId, $linkedStaffId);

            $karenzDatesByYear = $this->workspaceSupport->collectUsedKarenzDatesByCalendarYear(
                facilityId: $query->facilityId,
                staffId: $linkedStaffId,
                calendarYears: [$selectedCapacityYear],
                preloadedSnapshotsByYear: $snapshotsByYear,
            );
            $karenzUsed = count($karenzDatesByYear[$selectedCapacityYear] ?? []);
            $karenzMax = $facility->effectiveMaxKarenzDaysPerYear;
            $karenzRemaining = max(0, $karenzMax - $karenzUsed);

            if ($ownStaff !== null && $primarySnapshot !== null) {
                $projectedBalance = $this->balanceProjectionProvider?->projectForStaff(
                    facility: $facility,
                    staffId: $ownStaff->id,
                    referenceDate: $today,
                    preloadedSnapshotsByYear: $snapshotsByYear,
                );
                if ($projectedBalance !== null) {
                    $ownSummary = new OwnBalanceSummaryView(
                        staffId: $ownStaff->id->toString(),
                        staffDisplayName: $ownStaff->displayName,
                        areaName: $ownAreaName,
                        remainingLeaveDays: $projectedBalance->remainingLeaveDays,
                        remainingAzvDays: $projectedBalance->remainingAzvDays,
                        remainingRegenerationDays: $projectedBalance->remainingRegenerationDays,
                        overtimeBalanceMinutes: $projectedBalance->overtimeBalanceMinutes,
                        overtimeBalanceFormatted: $projectedBalance->overtimeBalanceFormatted,
                        karenzDaysUsed: $karenzUsed,
                        karenzDaysMax: $karenzMax,
                        karenzDaysRemaining: $karenzRemaining,
                        karenzYear: $selectedCapacityYear,
                    );
                } else {
                    $balances = $this->workspaceSupport->calculateStaffBalances($facility, $primarySnapshot, $ownStaff);
                    $ownSummary = new OwnBalanceSummaryView(
                        staffId: $ownStaff->id->toString(),
                        staffDisplayName: $ownStaff->displayName,
                        areaName: $ownAreaName,
                        remainingLeaveDays: $balances['remainingLeaveDays'],
                        remainingAzvDays: $balances['remainingAzvDays'],
                        remainingRegenerationDays: $balances['remainingRegenerationDays'],
                        overtimeBalanceMinutes: $balances['overtimeBalanceMinutes'],
                        overtimeBalanceFormatted: $balances['overtimeBalanceFormatted'],
                        karenzDaysUsed: $karenzUsed,
                        karenzDaysMax: $karenzMax,
                        karenzDaysRemaining: $karenzRemaining,
                        karenzYear: $selectedCapacityYear,
                    );
                }
            }

            $notices = WorkdayRangeExpander::extractFacilityDayNoticesByYearWeek($snapshotsByYear);
            $occupied = $this->workspaceSupport->collectOccupiedAbsences(
                facilityId: $query->facilityId,
                fromDateIso: $capacityFrom,
                toDateIso: $capacityTo,
                snapshotsByYear: $snapshotsByYear,
                facilityDayNoticesByYearWeek: $notices,
            );
            $ruleDefinitions = array_map(
                static fn (AbsenceQuotaRuleEntity $rule): QuotaRuleDefinition => $rule->toDefinition(),
                $this->quotaRuleRepository->findByFacility($query->facilityId),
            );

            $rawCapacityDays = $this->quotaEvaluator->buildCapacityCalendar(
                fromDateIso: $capacityFrom,
                toDateIso: $capacityTo,
                viewerAreaId: $ownStaff?->areaId,
                existingAbsences: $occupied,
                rules: $ruleDefinitions,
                facilityDayNoticesByYearWeek: $notices,
            );

            $ownDayOverlays = $this->buildOwnDayOverlays(
                facility: $facility,
                staffId: $linkedStaffId,
                ownRequests: $ownRequestEntities,
                ownSickLeaves: $ownSickEntities,
                snapshotsByYear: $snapshotsByYear,
                noticesByYearWeek: $notices,
            );

            foreach ($rawCapacityDays as $day) {
                $overlay = $ownDayOverlays[$day->date] ?? null;
                $capacityCalendar[] = $overlay !== null
                    ? new CapacityCalendarDay(
                        date: $day->date,
                        dateLabel: $day->dateLabel,
                        weekdayShort: $day->weekdayShort,
                        status: $day->status,
                        activeRuleName: $day->activeRuleName,
                        areaFreeSlots: $day->areaFreeSlots,
                        areaMaxAllowed: $day->areaMaxAllowed,
                        facilityFreeSlots: $day->facilityFreeSlots,
                        facilityMaxAllowed: $day->facilityMaxAllowed,
                        availabilityLabel: $day->availabilityLabel,
                        ownStatus: $overlay['status'],
                        ownLabel: $overlay['label'],
                        ownRequestId: $overlay['requestId'],
                        ownSickRecordId: $overlay['sickRecordId'],
                        canRequestCancellation: $overlay['canRequestCancellation'],
                        ownRequestRange: $overlay['requestRange'],
                        ownRequestDisplayLabel: $overlay['requestDisplayLabel'],
                    )
                    : $day;
            }

            $capacityMonths = $this->buildCapacityMonths($selectedCapacityYear, $todayIso, $capacityCalendar);

            $ownAbsenceRequests = array_map(
                fn (AbsenceRequestEntity $entity): AbsenceRequestItemView => $this->mapAbsenceRequest($entity, $staffById, $areaNamesById),
                $ownRequestEntities,
            );

            foreach ($ownAbsenceRequests as $ownItem) {
                if (
                    $ownItem->recordedByManagement
                    && $ownItem->status === AbsenceRequestStatus::Approved
                    && $ownItem->employeeConfirmationStatus->requiresAction()
                ) {
                    $ownPendingConfirmationAbsences[] = $ownItem;
                }
            }

            $ownSickLeaves = array_map(
                fn (SickLeaveRecordEntity $entity): SickLeaveItemView => $this->mapSickLeave($entity, $staffById, $areaNamesById),
                $ownSickEntities,
            );

            if ($facility->timeTrackingEnabled) {
                $ownTimeCorrectionRequests = array_map(
                    fn (TimeCorrectionRequestEntity $entity): TimeCorrectionItemView => $this->mapTimeCorrection($entity, $staffById, $areaNamesById),
                    $this->timeCorrectionRepository->findByFacilityAndStaff($query->facilityId, $linkedStaffId),
                );
            }

            if ($this->remoteWorkRequestRepository !== null) {
                $ownRemoteWorkEntities = $this->remoteWorkRequestRepository->findByFacilityAndStaff($query->facilityId, $linkedStaffId);
                foreach ($ownRemoteWorkEntities as $rwEntity) {
                    if ($rwEntity->getStatus() === RemoteWorkRequestStatus::Pending) {
                        $hasPendingOwnRemoteWorkRequest = true;
                    }
                    $ownRemoteWorkRequests[] = $this->mapRemoteWorkRequest($rwEntity, $staffById, $areaNamesById);
                }
            }
        }

        $pendingAbsenceRequests = [];
        $pendingCancellationRequests = [];
        $decidedAbsenceRequests = [];
        $disputedDirectAbsences = [];
        $pendingTimeCorrectionRequests = [];
        $decidedTimeCorrectionRequests = [];
        $pendingRemoteWorkRequests = [];
        $decidedRemoteWorkRequests = [];
        $quotaRules = [];
        $staffOptions = [];
        $recentSickLeaves = [];
        $activeKarenzSickLeaves = [];

        if ($canManageRequests || $canApproveLeadRequests) {
            if ($canManageRequests && $primarySnapshot !== null) {
                /** @var list<StaffMemberRecord> $eligibleStaff */
                $eligibleStaff = [];
                foreach ($primarySnapshot->staffMembers as $member) {
                    if (!$member->isActive) {
                        continue;
                    }
                    if (!$this->accessPolicy->isWithinPlanerAreaScope($query->actor, $member->areaId)) {
                        continue;
                    }
                    $eligibleStaff[] = $member;
                }

                /** @var array<string, bool> $linkedStaffLookup */
                $linkedStaffLookup = [];
                if (
                    $activeTab === LoadAbsenceRequestsHubQuery::TAB_APPROVALS
                    && $this->recipientLookup !== null
                    && $eligibleStaff !== []
                ) {
                    $linkedUsersByStaffId = $this->recipientLookup->findUserIdsForLinkedStaffIds(
                        $query->facilityId,
                        array_map(static fn (StaffMemberRecord $m): StaffId => $m->id, $eligibleStaff),
                    );
                    foreach (array_keys($linkedUsersByStaffId) as $linkedKey) {
                        $linkedStaffLookup[$linkedKey] = true;
                    }
                }

                foreach ($eligibleStaff as $member) {
                    $staffKey = $member->id->toString();
                    $staffOptions[] = [
                        'id' => $staffKey,
                        'displayName' => $member->displayName,
                        'areaName' => $member->areaId !== null ? ($areaNamesById[$member->areaId->toString()] ?? null) : null,
                        'hasLinkedAccount' => isset($linkedStaffLookup[$staffKey]),
                    ];
                }
            }

            foreach ($this->absenceRequestRepository->findByFacility($query->facilityId) as $entity) {
                $staff = $staffById[$entity->getStaffIdString()] ?? null;
                if (!$this->accessPolicy->isWithinPlanerAreaScope($query->actor, $staff?->areaId)) {
                    continue;
                }

                $requiresLead = $this->leadApprovalPolicy?->requiresLeadApprovalForStaff($facility->id, $entity->getStaffId()) ?? false;
                if (!$canManageRequests && !$requiresLead) {
                    continue;
                }

                $canDecide = $this->accessPolicy->canDecideAbsenceRequestForStaff($query->actor, $facility, $entity->getStaffId());
                $item = $this->mapAbsenceRequest($entity, $staffById, $areaNamesById, $canDecide, $requiresLead);
                if ($entity->getStatus() === AbsenceRequestStatus::Pending) {
                    $pendingAbsenceRequests[] = $item;
                } elseif ($entity->getStatus() === AbsenceRequestStatus::CancellationRequested) {
                    $pendingCancellationRequests[] = $item;
                } else {
                    $decidedAbsenceRequests[] = $item;
                    if (
                        $entity->isRecordedByManagement()
                        && $entity->getStatus() === AbsenceRequestStatus::Approved
                        && $entity->getEmployeeConfirmationStatus() === AbsenceEmployeeConfirmationStatus::Disputed
                    ) {
                        $disputedDirectAbsences[] = $item;
                    }
                }
            }

            if ($canManageRequests) {
                $quotaRules = array_map(
                    static function (AbsenceQuotaRuleEntity $rule) use ($areaNamesById): QuotaRuleItemView {
                        $targetAreaId = $rule->getTargetAreaId();
                        $targetAreaName = $targetAreaId !== null ? ($areaNamesById[$targetAreaId] ?? 'Unbekannter Bereich') : null;
                        $scope = $rule->getScope();

                        return new QuotaRuleItemView(
                            id: $rule->getId(),
                            name: $rule->getName(),
                            startDateIso: $rule->getStartDateIso(),
                            endDateIso: $rule->getEndDateIso(),
                            periodLabel: $rule->isDefaultRule()
                                ? 'Standard (alle Tage ohne Sonderzeitraum)'
                                : sprintf(
                                    '%s - %s',
                                    $rule->getStartDate()?->format('d.m.Y') ?? '',
                                    $rule->getEndDate()?->format('d.m.Y') ?? '',
                                ),
                            isDefaultRule: $rule->isDefaultRule(),
                            maxPerArea: $rule->getMaxPerArea(),
                            maxPerFacility: $rule->getMaxPerFacility(),
                            isActive: $rule->isActive(),
                            scope: $scope,
                            targetAreaId: $targetAreaId,
                            targetAreaName: $targetAreaName,
                            tierLabel: QuotaRuleDefinition::scopeLabel($scope),
                        );
                    },
                    $this->quotaRuleRepository->findByFacility($query->facilityId),
                );

                $recentSickLeaves = array_map(
                    fn (SickLeaveRecordEntity $sick): SickLeaveItemView => $this->mapSickLeave($sick, $staffById, $areaNamesById),
                    $this->sickLeaveRepository->findRecentByFacility($query->facilityId),
                );
            }

            foreach ($this->sickLeaveRepository->findActiveKarenzByFacility($query->facilityId) as $sick) {
                $requiresLead = $this->leadApprovalPolicy?->requiresLeadApprovalForStaff($facility->id, $sick->getStaffId()) ?? false;
                if (!$canManageRequests && !$requiresLead) {
                    continue;
                }

                $canDecide = $this->accessPolicy->canDecideAbsenceRequestForStaff($query->actor, $facility, $sick->getStaffId());
                $activeKarenzSickLeaves[] = $this->mapSickLeave($sick, $staffById, $areaNamesById, $canDecide, $requiresLead);
            }

            if ($this->remoteWorkRequestRepository !== null) {
                foreach ($this->remoteWorkRequestRepository->findByFacility($query->facilityId) as $rwEntity) {
                    $requiresLead = $this->leadApprovalPolicy?->requiresLeadApprovalForStaff($facility->id, $rwEntity->getStaffId()) ?? false;
                    if (!$canManageRequests && !$requiresLead) {
                        continue;
                    }

                    $canDecide = $this->accessPolicy->canDecideAbsenceRequestForStaff($query->actor, $facility, $rwEntity->getStaffId());
                    $item = $this->mapRemoteWorkRequest($rwEntity, $staffById, $areaNamesById, $canDecide, $requiresLead);
                    if ($rwEntity->getStatus() === RemoteWorkRequestStatus::Pending) {
                        $pendingRemoteWorkRequests[] = $item;
                    } else {
                        $decidedRemoteWorkRequests[] = $item;
                    }
                }
            }
        }

        if ($canDecideTimeCorrections && $facility->timeTrackingEnabled) {
            foreach ($this->timeCorrectionRepository->findByFacility($query->facilityId) as $entity) {
                $staff = $staffById[$entity->getStaffIdString()] ?? null;
                $requiresLead = $this->leadApprovalPolicy?->requiresLeadApprovalForStaff($facility->id, $entity->getStaffId()) ?? false;
                $canDecide = $this->accessPolicy->canDecideTimeCorrectionForStaff($query->actor, $facility, $staff?->areaId, $entity->getStaffId());
                if (!$canDecide) {
                    if (!$requiresLead || !$this->accessPolicy->canDecideTimeCorrectionForStaff($query->actor, $facility, $staff?->areaId, null)) {
                        continue;
                    }
                }

                $item = $this->mapTimeCorrection($entity, $staffById, $areaNamesById, $canDecide, $requiresLead);
                if ($entity->getStatus() === TimeCorrectionRequestStatus::Pending) {
                    $pendingTimeCorrectionRequests[] = $item;
                } else {
                    $decidedTimeCorrectionRequests[] = $item;
                }
            }
        }

        $annualCalendar = null;
        /** @var list<array{id: string, name: string}> $annualCalendarAreas */
        $annualCalendarAreas = [];
        $selectedCalendarAreaId = null;

        if ($activeTab === LoadAbsenceRequestsHubQuery::TAB_QUOTAS && $canManageRequests) {
            foreach ($areaNamesById as $areaIdStr => $areaName) {
                $annualCalendarAreas[] = ['id' => $areaIdStr, 'name' => $areaName];
            }
        }

        if ($activeTab === LoadAbsenceRequestsHubQuery::TAB_CALENDAR && $canAccessAnnualCalendar) {
            foreach ($areaNamesById as $areaIdStr => $areaName) {
                if (!$this->accessPolicy->isWithinPlanerAreaScope($query->actor, AreaId::fromString($areaIdStr))) {
                    continue;
                }
                $annualCalendarAreas[] = ['id' => $areaIdStr, 'name' => $areaName];
            }

            if ($this->annualCalendarHandler !== null) {
                $annualCalendar = $this->annualCalendarHandler->handle(
                    query: new BuildAnnualAbsenceCalendarQuery(
                        facilityId: $query->facilityId,
                        actor: $query->actor,
                        year: $selectedCapacityYear,
                        requestedAreaId: $query->calendarAreaId,
                    ),
                    preloadedSnapshotsByYear: $snapshotsByYear,
                    preloadedAreasById: $areaNamesById,
                );
                $selectedCalendarAreaId = $annualCalendar->selectedAreaId;
            }
        }

        $effectiveCatalog = $facility->effectiveScheduleCodeCatalog($primarySnapshot->scheduleCodeTemplates ?? []);
        $requestableCustomCodes = array_map(
            static fn (ScheduleCodeDefinition $def): array => [
                'code' => $def->code,
                'fullName' => $def->fullName,
                'cssSlug' => $def->cssSlug(),
                'isSensitive' => $def->isSensitive,
                'effectSummary' => $def->effectSummaryLabel(),
            ],
            $effectiveCatalog->requestableCustomDefinitions(),
        );
        $showAzvTile = $facility->effectiveAzvEnabled
            || ($ownSummary !== null && abs($ownSummary->remainingAzvDays) > 0.0001);
        $showRtTile = $facility->effectiveRtEnabled
            || ($ownSummary !== null && abs($ownSummary->remainingRegenerationDays) > 0.0001);

        return new AbsenceRequestsHubView(
            facilityId: $facility->id->toString(),
            facilityName: $facility->name,
            planningYear: $facility->planningYear,
            timeTrackingEnabled: $facility->timeTrackingEnabled,
            autoApproveHourlyOvertimeReduction: $facility->autoApproveHourlyOvertimeReduction,
            canSubmitOwn: $canSubmitOwn,
            canManageRequests: $canManageRequests,
            canDecideTimeCorrections: $canDecideTimeCorrections,
            workspaceLoaded: $workspaceLoaded,
            activeTab: $activeTab,
            todayIso: $todayIso,
            selectedCapacityMonth: $selectedMonth,
            capacityRangeLabel: $capacityRangeLabel,
            ownSummary: $ownSummary,
            capacityCalendar: $capacityCalendar,
            ownAbsenceRequests: $ownAbsenceRequests,
            ownTimeCorrectionRequests: $ownTimeCorrectionRequests,
            pendingAbsenceRequests: $pendingAbsenceRequests,
            decidedAbsenceRequests: array_slice($decidedAbsenceRequests, 0, 25),
            pendingTimeCorrectionRequests: $pendingTimeCorrectionRequests,
            decidedTimeCorrectionRequests: array_slice($decidedTimeCorrectionRequests, 0, 25),
            quotaRules: $quotaRules,
            staffOptions: $staffOptions,
            recentSickLeaves: $recentSickLeaves,
            ownRemoteWorkAllowed: $ownRemoteWorkAllowed,
            hasPendingOwnRemoteWorkRequest: $hasPendingOwnRemoteWorkRequest,
            ownRemoteWorkRequests: $ownRemoteWorkRequests,
            pendingRemoteWorkRequests: $pendingRemoteWorkRequests,
            decidedRemoteWorkRequests: array_slice($decidedRemoteWorkRequests, 0, 25),
            selectedCapacityYear: $selectedCapacityYear,
            availableCapacityYears: $availableCapacityYears,
            capacityMonths: $capacityMonths,
            ownSickLeaves: $ownSickLeaves,
            pendingCancellationRequests: $pendingCancellationRequests,
            activeKarenzSickLeaves: $activeKarenzSickLeaves,
            effectiveMaxKarenzDaysPerYear: $facility->effectiveMaxKarenzDaysPerYear,
            azvEnabled: $facility->effectiveAzvEnabled,
            rtEnabled: $facility->effectiveRtEnabled,
            buEnabled: $facility->effectiveBuEnabled,
            showAzvTile: $showAzvTile,
            showRtTile: $showRtTile,
            requestableCustomCodes: $requestableCustomCodes,
            canApproveLeadRequests: $canApproveLeadRequests,
            canAccessAnnualCalendar: $canAccessAnnualCalendar,
            ownPendingConfirmationAbsences: $ownPendingConfirmationAbsences,
            disputedDirectAbsences: $disputedDirectAbsences,
            annualCalendar: $annualCalendar,
            annualCalendarAreas: $annualCalendarAreas,
            selectedCalendarAreaId: $selectedCalendarAreaId,
        );
    }

    private function resolveActiveTab(
        ?string $requestedTab,
        bool $canSubmitOwn,
        bool $canManageRequests,
        bool $canApproveLeadRequests,
        bool $canDecideTimeCorrections,
        bool $canAccessAnnualCalendar,
    ): string {
        $allowed = [];
        if ($canSubmitOwn) {
            $allowed[] = LoadAbsenceRequestsHubQuery::TAB_REQUESTS;
        }
        if ($canManageRequests || $canApproveLeadRequests || $canDecideTimeCorrections) {
            $allowed[] = LoadAbsenceRequestsHubQuery::TAB_APPROVALS;
        }
        if ($canAccessAnnualCalendar) {
            $allowed[] = LoadAbsenceRequestsHubQuery::TAB_CALENDAR;
        }
        if ($canManageRequests) {
            $allowed[] = LoadAbsenceRequestsHubQuery::TAB_QUOTAS;
            $allowed[] = LoadAbsenceRequestsHubQuery::TAB_SICK_LEAVE;
        }

        if ($requestedTab !== null && in_array($requestedTab, $allowed, true)) {
            return $requestedTab;
        }

        if ($canManageRequests || $canApproveLeadRequests) {
            return LoadAbsenceRequestsHubQuery::TAB_APPROVALS;
        }

        if ($canSubmitOwn) {
            return LoadAbsenceRequestsHubQuery::TAB_REQUESTS;
        }

        return $allowed[0] ?? LoadAbsenceRequestsHubQuery::TAB_REQUESTS;
    }

    private function resolveCapacityYear(int $currentYear, ?int $requestedYear, ?string $rawMonth): int
    {
        if (
            $requestedYear !== null
            && $requestedYear >= WorkspaceSnapshot::MIN_PLANNING_YEAR
            && $requestedYear <= WorkspaceSnapshot::MAX_PLANNING_YEAR
        ) {
            return $requestedYear;
        }

        $trimmed = $rawMonth !== null ? trim($rawMonth) : '';
        if (preg_match('/^(\d{4})-(\d{2})$/', $trimmed, $matches) === 1) {
            $year = (int) $matches[1];
            if ($year >= WorkspaceSnapshot::MIN_PLANNING_YEAR && $year <= WorkspaceSnapshot::MAX_PLANNING_YEAR) {
                return $year;
            }
        }

        return $currentYear;
    }

    /**
     * Builds own-only day markers for the logged-in employee (strict DSGVO: zero peer data!).
     *
     * @param list<AbsenceRequestEntity>                 $ownRequests
     * @param list<SickLeaveRecordEntity>                $ownSickLeaves
     * @param array<int, WorkspaceSnapshot>              $snapshotsByYear
     * @param array<int, array<int, array<int, string>>> $noticesByYearWeek
     *
     * @return array<string, array{status: string, label: string, requestId: ?string, sickRecordId: ?string, canRequestCancellation: bool, requestRange: ?string, requestDisplayLabel: ?string}>
     */
    private function buildOwnDayOverlays(
        FacilitySummary $facility,
        StaffId $staffId,
        array $ownRequests,
        array $ownSickLeaves,
        array $snapshotsByYear,
        array $noticesByYearWeek,
    ): array {
        /** @var array<string, array{status: string, label: string, requestId: ?string, sickRecordId: ?string, canRequestCancellation: bool, requestRange: ?string, requestDisplayLabel: ?string}> $overlays */
        $overlays = [];
        $staffKey = $staffId->toString();

        // 1) Existing schedule entries for the viewer themselves
        foreach ($snapshotsByYear as $isoYear => $snapshot) {
            $maxWeeks = IsoWeek::weeksInYear($isoYear);
            $effectiveScheduleCatalog = $facility->effectiveScheduleCodeCatalog($snapshot->scheduleCodeTemplates);
            $effectiveCatalog = AbsenceCodeCatalog::withScheduleCodeCatalog($effectiveScheduleCatalog);

            foreach ($snapshot->weeks as $week) {
                if ($week->weekNumber < 1 || $week->weekNumber > $maxWeeks) {
                    continue;
                }
                $isoWeek = new IsoWeek($isoYear, $week->weekNumber);
                $workdays = $isoWeek->workdays();
                foreach ($week->employeeRows as $row) {
                    if ($row->staffId->toString() !== $staffKey) {
                        continue;
                    }
                    foreach ($row->days as $dayOfWeek => $dayEntry) {
                        if ($dayOfWeek < 1 || $dayOfWeek > 5 || $dayEntry->dayNote === null) {
                            continue;
                        }
                        $dateIso = $workdays[$dayOfWeek - 1]->format('Y-m-d');
                        $counter = $effectiveCatalog->annualCounterType($dayEntry->dayNote);
                        if ($counter === AnnualCounterType::Karenztag) {
                            $overlays[$dateIso] = ['status' => 'sick_ko', 'label' => 'KO', 'requestId' => null, 'sickRecordId' => null, 'canRequestCancellation' => false, 'requestRange' => null, 'requestDisplayLabel' => 'Karenztag (KO)'];
                            continue;
                        }
                        if ($counter === AnnualCounterType::KrankMitAttest) {
                            $overlays[$dateIso] = ['status' => 'sick_ka', 'label' => 'KA', 'requestId' => null, 'sickRecordId' => null, 'canRequestCancellation' => false, 'requestRange' => null, 'requestDisplayLabel' => 'Krank mit Attest (KA)'];
                            continue;
                        }
                        if ($counter === AnnualCounterType::Kindkrank) {
                            $overlays[$dateIso] = ['status' => 'sick_kk', 'label' => 'KK', 'requestId' => null, 'sickRecordId' => null, 'canRequestCancellation' => false, 'requestRange' => null, 'requestDisplayLabel' => 'Kindkrank (KK)'];
                            continue;
                        }
                        if ($counter === AnnualCounterType::Krank) {
                            $overlays[$dateIso] = ['status' => 'sick_k', 'label' => 'K', 'requestId' => null, 'sickRecordId' => null, 'canRequestCancellation' => false, 'requestRange' => null, 'requestDisplayLabel' => 'Krank (K)'];
                            continue;
                        }
                        if ($counter === AnnualCounterType::Bildungsurlaub) {
                            $overlays[$dateIso] = ['status' => 'approved', 'label' => 'BU', 'requestId' => null, 'sickRecordId' => null, 'canRequestCancellation' => false, 'requestRange' => null, 'requestDisplayLabel' => 'Bildungsurlaub (BU)'];
                            continue;
                        }
                        $rolling = $effectiveCatalog->rollingAccountType($dayEntry->dayNote);
                        if ($rolling === RollingAccountType::Vacation) {
                            $overlays[$dateIso] = ['status' => 'approved', 'label' => 'U', 'requestId' => null, 'sickRecordId' => null, 'canRequestCancellation' => false, 'requestRange' => null, 'requestDisplayLabel' => 'Urlaub'];
                            continue;
                        }
                        if ($rolling === RollingAccountType::Azv) {
                            $overlays[$dateIso] = ['status' => 'approved', 'label' => 'AZV', 'requestId' => null, 'sickRecordId' => null, 'canRequestCancellation' => false, 'requestRange' => null, 'requestDisplayLabel' => 'AZV'];
                            continue;
                        }
                        if ($rolling === RollingAccountType::Regeneration) {
                            $overlays[$dateIso] = ['status' => 'approved', 'label' => 'RT', 'requestId' => null, 'sickRecordId' => null, 'canRequestCancellation' => false, 'requestRange' => null, 'requestDisplayLabel' => 'Regenerationstag (RT)'];
                            continue;
                        }
                        if ($this->quotaEvaluator->isQuotaRelevantScheduleNote($dayEntry->dayNote)) {
                            $overlays[$dateIso] = ['status' => 'approved', 'label' => 'MZ', 'requestId' => null, 'sickRecordId' => null, 'canRequestCancellation' => false, 'requestRange' => null, 'requestDisplayLabel' => 'Mehrzeitabbau'];
                            continue;
                        }

                        foreach ($effectiveCatalog->splitTokens($dayEntry->dayNote) as $token) {
                            $customDef = $effectiveScheduleCatalog->matchCustomToken($token);
                            if ($customDef !== null && !in_array($customDef->effect, [ScheduleCodeEffect::HintOnly, ScheduleCodeEffect::NoBreakOverride], true)) {
                                $overlays[$dateIso] = ['status' => 'approved', 'label' => $customDef->code, 'requestId' => null, 'sickRecordId' => null, 'canRequestCancellation' => false, 'requestRange' => null, 'requestDisplayLabel' => $customDef->fullName];
                                break;
                            }
                        }
                    }
                }
            }
        }

        // 2) Viewer's own absence requests (Pending, Approved, CancellationRequested)
        foreach ($ownRequests as $req) {
            $status = $req->getStatus();
            if (!in_array($status, [AbsenceRequestStatus::Pending, AbsenceRequestStatus::Approved, AbsenceRequestStatus::CancellationRequested], true)) {
                continue;
            }

            $shortType = match ($req->getType()) {
                AbsenceRequestType::Urlaub => 'U',
                AbsenceRequestType::Azv => 'AZV',
                AbsenceRequestType::Regenerationstag => 'RT',
                AbsenceRequestType::Bildungsurlaub => 'BU',
                AbsenceRequestType::OvertimeReductionDay,
                AbsenceRequestType::OvertimeReductionHourly => 'MZ',
                AbsenceRequestType::CustomCode => $req->getCustomCode() ?? 'CODE',
            };

            $ownStatus = match ($status) {
                AbsenceRequestStatus::Pending => 'pending',
                AbsenceRequestStatus::CancellationRequested => 'cancellation_requested',
                AbsenceRequestStatus::Approved => 'approved',
            };
            $label = match ($status) {
                AbsenceRequestStatus::Pending => $shortType.'?',
                AbsenceRequestStatus::CancellationRequested => $shortType.' (R)',
                AbsenceRequestStatus::Approved => $shortType,
            };
            $startGerman = $req->getStartDate()->format('d.m.Y');
            $endGerman = $req->getEndDate()->format('d.m.Y');
            $requestRange = $startGerman === $endGerman ? $startGerman : sprintf('%s - %s', $startGerman, $endGerman);
            $requestDisplayLabel = $req->getEffectiveLabel();

            $slots = $this->rangeExpander->expand($req->getStartDateIso(), $req->getEndDateIso(), $noticesByYearWeek);
            foreach ($slots as $slot) {
                $overlays[$slot->dateIso] = [
                    'status' => $ownStatus,
                    'label' => $label,
                    'requestId' => $req->getId(),
                    'sickRecordId' => null,
                    'canRequestCancellation' => $status === AbsenceRequestStatus::Approved,
                    'requestRange' => $requestRange,
                    'requestDisplayLabel' => $requestDisplayLabel,
                ];
            }
        }

        // 3) Viewer's own sick leaves (highest visual priority)
        foreach ($ownSickLeaves as $sick) {
            [$sickStatus, $sickLabel] = match ($sick->getSickLeaveType()) {
                SickLeaveType::Karenztag => ['sick_ko', 'KO'],
                SickLeaveType::KrankMitAttest => ['sick_ka', 'KA'],
                SickLeaveType::Kindkrank => ['sick_kk', 'KK'],
                SickLeaveType::Krank => ['sick_k', 'K'],
            };

            $slots = $this->rangeExpander->expand($sick->getStartDateIso(), $sick->getEndDateIso(), $noticesByYearWeek);
            foreach ($slots as $slot) {
                $overlays[$slot->dateIso] = [
                    'status' => $sickStatus,
                    'label' => $sickLabel,
                    'requestId' => null,
                    'sickRecordId' => $sick->getId(),
                    'canRequestCancellation' => false,
                    'requestRange' => null,
                    'requestDisplayLabel' => $sick->getSickLeaveType()->label(),
                ];
            }
        }

        return $overlays;
    }

    /**
     * @param list<CapacityCalendarDay> $capacityCalendar
     *
     * @return list<CapacityCalendarMonth>
     */
    private function buildCapacityMonths(int $year, string $todayIso, array $capacityCalendar): array
    {
        /** @var array<string, CapacityCalendarDay> $byDate */
        $byDate = [];
        foreach ($capacityCalendar as $day) {
            $byDate[$day->date] = $day;
        }

        $utc = new \DateTimeZone('UTC');
        $months = [];
        for ($month = 1; $month <= 12; ++$month) {
            $firstDay = new \DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month), $utc);
            $daysInMonth = (int) $firstDay->format('t');
            $leadingEmptyDays = ((int) $firstDay->format('N')) - 1;

            /** @var list<CapacityCalendarCell> $cells */
            $cells = [];
            for ($d = 1; $d <= $daysInMonth; ++$d) {
                $date = new \DateTimeImmutable(sprintf('%04d-%02d-%02d', $year, $month, $d), $utc);
                $isoDate = $date->format('Y-m-d');
                $dayOfWeek = (int) $date->format('N');
                $cells[] = [
                    'dayOfMonth' => $d,
                    'isoDate' => $isoDate,
                    'dateGerman' => $date->format('d.m.Y'),
                    'isWeekend' => $dayOfWeek >= 6,
                    'isToday' => $isoDate === $todayIso,
                    'day' => $byDate[$isoDate] ?? null,
                ];
            }

            $months[] = [
                'monthNumber' => $month,
                'monthName' => self::MONTH_NAMES[$month],
                'leadingEmptyDays' => $leadingEmptyDays,
                'days' => $cells,
            ];
        }

        return $months;
    }

    /**
     * @param array<string, StaffMemberRecord> $staffById
     * @param array<string, string>            $areaNamesById
     */
    private function mapAbsenceRequest(
        AbsenceRequestEntity $entity,
        array $staffById,
        array $areaNamesById,
        bool $canDecide = true,
        bool $requiresLeadApproval = false,
    ): AbsenceRequestItemView {
        $staff = $staffById[$entity->getStaffIdString()] ?? null;
        $areaName = $staff?->areaId !== null ? ($areaNamesById[$staff->areaId->toString()] ?? null) : null;

        $startLabel = $entity->getStartDate()->format('d.m.Y');
        $endLabel = $entity->getEndDate()->format('d.m.Y');
        $dateRangeLabel = $startLabel === $endLabel ? $startLabel : sprintf('%s - %s', $startLabel, $endLabel);

        return new AbsenceRequestItemView(
            id: $entity->getId(),
            staffId: $entity->getStaffIdString(),
            staffDisplayName: $staff !== null ? $staff->displayName : 'Unbekannter Mitarbeiter',
            areaName: $areaName,
            type: $entity->getType(),
            startDateIso: $entity->getStartDateIso(),
            endDateIso: $entity->getEndDateIso(),
            dateRangeLabel: $dateRangeLabel,
            hourlyWindow: $entity->getHourlyWindowFormatted(),
            employeeNote: $entity->getEmployeeNote(),
            status: $entity->getStatus(),
            quotaExceededAtSubmission: $entity->isQuotaExceededAtSubmission(),
            quotaWarningSummary: $entity->getQuotaWarningSummary(),
            decidedByDisplayName: $entity->getDecidedByDisplayName(),
            decisionReason: $entity->getDecisionReason(),
            decidedAtLabel: $entity->getDecidedAt()?->format('d.m.Y H:i'),
            createdAtLabel: $entity->getCreatedAt()->format('d.m.Y H:i'),
            cancellationRequestedAtLabel: $entity->getCancellationRequestedAt()?->format('d.m.Y H:i'),
            cancellationReason: $entity->getCancellationReason(),
            cancellationDecidedByDisplayName: $entity->getCancellationDecidedByDisplayName(),
            cancellationDecisionReason: $entity->getCancellationDecisionReason(),
            cancellationDecidedAtLabel: $entity->getCancellationDecidedAt()?->format('d.m.Y H:i'),
            customCode: $entity->getCustomCode(),
            customCodeLabel: $entity->getCustomCodeLabel(),
            canDecide: $canDecide,
            requiresLeadApproval: $requiresLeadApproval,
            recordedByManagement: $entity->isRecordedByManagement(),
            employeeConfirmationStatus: $entity->getEmployeeConfirmationStatus(),
            employeeConfirmedAtLabel: $entity->getEmployeeConfirmedAt()?->format('d.m.Y H:i'),
            employeeConfirmationNote: $entity->getEmployeeConfirmationNote(),
        );
    }

    /**
     * @param array<string, StaffMemberRecord> $staffById
     * @param array<string, string>            $areaNamesById
     */
    private function mapTimeCorrection(
        TimeCorrectionRequestEntity $entity,
        array $staffById,
        array $areaNamesById,
        bool $canDecide = true,
        bool $requiresLeadApproval = false,
    ): TimeCorrectionItemView {
        $staff = $staffById[$entity->getStaffIdString()] ?? null;
        $areaName = $staff?->areaId !== null ? ($areaNamesById[$staff->areaId->toString()] ?? null) : null;

        return new TimeCorrectionItemView(
            id: $entity->getId(),
            staffId: $entity->getStaffIdString(),
            staffDisplayName: $staff !== null ? $staff->displayName : 'Unbekannter Mitarbeiter',
            areaName: $areaName,
            workDateIso: $entity->getWorkDateIso(),
            workDateLabel: $entity->getWorkDate()->format('d.m.Y'),
            proposedTimeRange: $entity->getProposedTimeRangeFormatted(),
            proposedBreakMinutes: $entity->getProposedBreakMinutes(),
            reason: $entity->getReason(),
            status: $entity->getStatus(),
            decidedByDisplayName: $entity->getDecidedByDisplayName(),
            decisionReason: $entity->getDecisionReason(),
            decidedAtLabel: $entity->getDecidedAt()?->format('d.m.Y H:i'),
            createdAtLabel: $entity->getCreatedAt()->format('d.m.Y H:i'),
            canDecide: $canDecide,
            requiresLeadApproval: $requiresLeadApproval,
        );
    }

    /**
     * @param array<string, StaffMemberRecord> $staffById
     * @param array<string, string>            $areaNamesById
     */
    private function mapSickLeave(
        SickLeaveRecordEntity $entity,
        array $staffById,
        array $areaNamesById,
        bool $canDecide = true,
        bool $requiresLeadApproval = false,
    ): SickLeaveItemView {
        $staff = $staffById[$entity->getStaffIdString()] ?? null;
        $areaName = $staff?->areaId !== null ? ($areaNamesById[$staff->areaId->toString()] ?? null) : null;

        $startLabel = $entity->getStartDate()->format('d.m.Y');
        $endLabel = $entity->getEndDate()->format('d.m.Y');
        $dateRangeLabel = $startLabel === $endLabel ? $startLabel : sprintf('%s - %s', $startLabel, $endLabel);

        return new SickLeaveItemView(
            id: $entity->getId(),
            staffDisplayName: $staff !== null ? $staff->displayName : 'Unbekannter Mitarbeiter',
            areaName: $areaName,
            sickLeaveType: $entity->getSickLeaveType(),
            dateRangeLabel: $dateRangeLabel,
            note: $entity->getNote(),
            createdAtLabel: $entity->getCreatedAt()->format('d.m.Y H:i'),
            staffId: $entity->getStaffIdString(),
            startDateIso: $entity->getStartDateIso(),
            endDateIso: $entity->getEndDateIso(),
            source: $entity->getSource(),
            isSelfService: $entity->isSelfService(),
            isCertificateRequested: $entity->isCertificateRequested(),
            certificateRequestedAtLabel: $entity->getCertificateRequestedAt()?->format('d.m.Y H:i'),
            certificateRequestedByDisplayName: $entity->getCertificateRequestedByDisplayName(),
            certificateRequestNote: $entity->getCertificateRequestNote(),
            canDecide: $canDecide,
            requiresLeadApproval: $requiresLeadApproval,
        );
    }

    /**
     * @param array<string, StaffMemberRecord> $staffById
     * @param array<string, string>            $areaNamesById
     */
    private function mapRemoteWorkRequest(
        RemoteWorkAuthorizationRequestEntity $entity,
        array $staffById,
        array $areaNamesById,
        bool $canDecide = true,
        bool $requiresLeadApproval = false,
    ): RemoteWorkRequestItemView {
        $staff = $staffById[$entity->getStaffIdString()] ?? null;
        $areaName = $staff?->areaId !== null ? ($areaNamesById[$staff->areaId->toString()] ?? null) : null;

        return new RemoteWorkRequestItemView(
            id: $entity->getId(),
            staffId: $entity->getStaffIdString(),
            staffDisplayName: $staff !== null ? $staff->displayName : 'Unbekannter Mitarbeiter',
            areaName: $areaName,
            reason: $entity->getReason(),
            status: $entity->getStatus(),
            decidedByDisplayName: $entity->getDecidedByDisplayName(),
            decisionReason: $entity->getDecisionReason(),
            decidedAtLabel: $entity->getDecidedAt()?->format('d.m.Y H:i'),
            createdAtLabel: $entity->getCreatedAt()->format('d.m.Y H:i'),
            canDecide: $canDecide,
            requiresLeadApproval: $requiresLeadApproval,
        );
    }
}
