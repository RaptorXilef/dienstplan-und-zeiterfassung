<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Application\Hub;

use App\AbsenceRequests\Application\AbsenceRequestsAccessDeniedException;
use App\AbsenceRequests\Application\AbsenceRequestsNotFoundException;
use App\AbsenceRequests\Application\Port\AbsenceQuotaRuleRepositoryInterface;
use App\AbsenceRequests\Application\Port\AbsenceRequestRepositoryInterface;
use App\AbsenceRequests\Application\Port\RemoteWorkRequestRepositoryInterface;
use App\AbsenceRequests\Application\Port\SickLeaveRecordRepositoryInterface;
use App\AbsenceRequests\Application\Port\TimeCorrectionRequestRepositoryInterface;
use App\AbsenceRequests\Application\Security\AbsenceRequestsAccessPolicy;
use App\AbsenceRequests\Application\Support\WorkspaceAbsenceSupport;
use App\AbsenceRequests\Domain\AbsenceQuotaEvaluator;
use App\AbsenceRequests\Domain\AbsenceRequestStatus;
use App\AbsenceRequests\Domain\QuotaRuleDefinition;
use App\AbsenceRequests\Domain\RemoteWorkRequestStatus;
use App\AbsenceRequests\Domain\TimeCorrectionRequestStatus;
use App\AbsenceRequests\Domain\WorkdayRangeExpander;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\AbsenceQuotaRuleEntity;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\AbsenceRequestEntity;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\RemoteWorkAuthorizationRequestEntity;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\SickLeaveRecordEntity;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\TimeCorrectionRequestEntity;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Workspace\StaffMemberRecord;
use App\SharedKernel\Domain\ClockInterface;

final readonly class LoadAbsenceRequestsHubHandler
{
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
        $canDecideTimeCorrections = $this->accessPolicy->canDecideAnyTimeCorrection($query->actor, $facility);

        $activeTab = $this->resolveActiveTab(
            requestedTab: $query->requestedTab,
            canSubmitOwn: $canSubmitOwn,
            canManageRequests: $canManageRequests,
            canDecideTimeCorrections: $canDecideTimeCorrections,
        );

        $today = $this->clock->today();
        $todayIso = $today->format('Y-m-d');

        [$capacityFrom, $capacityTo, $selectedMonth, $capacityRangeLabel] = $this->resolveCapacityRange(
            $today,
            $query->capacityMonth,
        );

        $yearsToLoad = array_values(array_unique(array_merge(
            [$facility->planningYear, (int) $today->format('Y')],
            $this->rangeExpander->resolveIsoYears($capacityFrom, $capacityTo),
        )));
        $snapshotsByYear = $this->workspaceSupport->loadSnapshotsForYears($query->facilityId, $yearsToLoad);
        $primarySnapshot = $snapshotsByYear[$facility->planningYear] ?? null;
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
        $ownAbsenceRequests = [];
        $ownTimeCorrectionRequests = [];
        $ownRemoteWorkAllowed = false;
        $hasPendingOwnRemoteWorkRequest = false;
        $ownRemoteWorkRequests = [];

        $linkedStaffId = $query->actor->getLinkedStaffId();
        if ($canSubmitOwn && $linkedStaffId !== null) {
            $ownStaff = $staffById[$linkedStaffId->toString()] ?? null;
            $ownRemoteWorkAllowed = $ownStaff !== null && $ownStaff->remoteWorkAllowed;
            $ownAreaName = $ownStaff?->areaId !== null
                ? ($areaNamesById[$ownStaff->areaId->toString()] ?? null)
                : null;

            if ($ownStaff !== null && $primarySnapshot !== null) {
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
                );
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

            $capacityCalendar = $this->quotaEvaluator->buildCapacityCalendar(
                fromDateIso: $capacityFrom,
                toDateIso: $capacityTo,
                viewerAreaId: $ownStaff?->areaId,
                existingAbsences: $occupied,
                rules: $ruleDefinitions,
                facilityDayNoticesByYearWeek: $notices,
            );

            $ownAbsenceRequests = array_map(
                fn (AbsenceRequestEntity $entity): AbsenceRequestItemView => $this->mapAbsenceRequest($entity, $staffById, $areaNamesById),
                $this->absenceRequestRepository->findByFacilityAndStaff($query->facilityId, $linkedStaffId),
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
        $decidedAbsenceRequests = [];
        $pendingTimeCorrectionRequests = [];
        $decidedTimeCorrectionRequests = [];
        $pendingRemoteWorkRequests = [];
        $decidedRemoteWorkRequests = [];
        $quotaRules = [];
        $staffOptions = [];
        $recentSickLeaves = [];

        if ($canManageRequests) {
            if ($primarySnapshot !== null) {
                foreach ($primarySnapshot->staffMembers as $member) {
                    if (!$member->isActive) {
                        continue;
                    }
                    $staffOptions[] = [
                        'id' => $member->id->toString(),
                        'displayName' => $member->displayName,
                        'areaName' => $member->areaId !== null ? ($areaNamesById[$member->areaId->toString()] ?? null) : null,
                    ];
                }
            }

            foreach ($this->absenceRequestRepository->findByFacility($query->facilityId) as $entity) {
                $item = $this->mapAbsenceRequest($entity, $staffById, $areaNamesById);
                if ($entity->getStatus() === AbsenceRequestStatus::Pending) {
                    $pendingAbsenceRequests[] = $item;
                } else {
                    $decidedAbsenceRequests[] = $item;
                }
            }

            $quotaRules = array_map(
                static fn (AbsenceQuotaRuleEntity $rule): QuotaRuleItemView => new QuotaRuleItemView(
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
                ),
                $this->quotaRuleRepository->findByFacility($query->facilityId),
            );

            $recentSickLeaves = array_map(
                fn (SickLeaveRecordEntity $sick): SickLeaveItemView => $this->mapSickLeave($sick, $staffById, $areaNamesById),
                $this->sickLeaveRepository->findRecentByFacility($query->facilityId),
            );

            if ($this->remoteWorkRequestRepository !== null) {
                foreach ($this->remoteWorkRequestRepository->findByFacility($query->facilityId) as $rwEntity) {
                    $item = $this->mapRemoteWorkRequest($rwEntity, $staffById, $areaNamesById);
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
                if (!$this->accessPolicy->canDecideTimeCorrectionForStaff($query->actor, $facility, $staff?->areaId)) {
                    continue;
                }

                $item = $this->mapTimeCorrection($entity, $staffById, $areaNamesById);
                if ($entity->getStatus() === TimeCorrectionRequestStatus::Pending) {
                    $pendingTimeCorrectionRequests[] = $item;
                } else {
                    $decidedTimeCorrectionRequests[] = $item;
                }
            }
        }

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
        );
    }

    private function resolveActiveTab(
        ?string $requestedTab,
        bool $canSubmitOwn,
        bool $canManageRequests,
        bool $canDecideTimeCorrections,
    ): string {
        $allowed = [];
        if ($canSubmitOwn) {
            $allowed[] = LoadAbsenceRequestsHubQuery::TAB_REQUESTS;
        }
        if ($canManageRequests || $canDecideTimeCorrections) {
            $allowed[] = LoadAbsenceRequestsHubQuery::TAB_APPROVALS;
        }
        if ($canManageRequests) {
            $allowed[] = LoadAbsenceRequestsHubQuery::TAB_QUOTAS;
            $allowed[] = LoadAbsenceRequestsHubQuery::TAB_SICK_LEAVE;
        }

        if ($requestedTab !== null && in_array($requestedTab, $allowed, true)) {
            return $requestedTab;
        }

        if ($canManageRequests) {
            return LoadAbsenceRequestsHubQuery::TAB_APPROVALS;
        }

        if ($canSubmitOwn) {
            return LoadAbsenceRequestsHubQuery::TAB_REQUESTS;
        }

        return $allowed[0] ?? LoadAbsenceRequestsHubQuery::TAB_REQUESTS;
    }

    /**
     * @return array{0: string, 1: string, 2: ?string, 3: string}
     */
    private function resolveCapacityRange(\DateTimeImmutable $today, ?string $rawMonth): array
    {
        $trimmed = $rawMonth !== null ? trim($rawMonth) : '';
        if (preg_match('/^(\d{4})-(\d{2})$/', $trimmed, $matches) === 1) {
            $year = (int) $matches[1];
            $month = (int) $matches[2];
            if ($year >= 2000 && $year <= 2100 && $month >= 1 && $month <= 12) {
                $firstDay = new \DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month), new \DateTimeZone('UTC'));
                $lastDay = $firstDay->modify('last day of this month');

                return [
                    $firstDay->format('Y-m-d'),
                    $lastDay->format('Y-m-d'),
                    sprintf('%04d-%02d', $year, $month),
                    sprintf('%s - %s', $firstDay->format('d.m.Y'), $lastDay->format('d.m.Y')),
                ];
            }
        }

        $mondayOffset = ((int) $today->format('N')) - 1;
        $start = $today->modify(sprintf('-%d days', $mondayOffset));
        $end = $start->modify('+55 days'); // 8 full weeks

        return [
            $start->format('Y-m-d'),
            $end->format('Y-m-d'),
            null,
            sprintf('Naechste 8 Wochen (%s - %s)', $start->format('d.m.Y'), $end->format('d.m.Y')),
        ];
    }

    /**
     * @param array<string, StaffMemberRecord> $staffById
     * @param array<string, string>            $areaNamesById
     */
    private function mapAbsenceRequest(
        AbsenceRequestEntity $entity,
        array $staffById,
        array $areaNamesById,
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
        );
    }
}
