<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Infrastructure\Persistence;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\ShiftPlanning\DashboardShiftChangeItem;
use App\Contracts\ShiftPlanning\ShiftChangeDashboardProviderInterface;
use App\Contracts\ShiftPlanning\ShiftChangeDashboardSummary;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\ShiftPlanning\Application\ChangeProposal\ShiftChangeProposalRepositoryInterface;
use App\ShiftPlanning\Domain\ChangeProposal\ShiftChangeProposalStatus;
use App\ShiftPlanning\Domain\ChangeProposal\ShiftChangeProposalType;

final readonly class DoctrineShiftChangeDashboardProvider implements ShiftChangeDashboardProviderInterface
{
    private const int RECENT_DECIDED_WINDOW_DAYS = 14;
    private const int MAX_ITEMS_PER_BUCKET = 5;

    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private PlanningWorkspaceRepositoryInterface $workspaceRepository,
        private ShiftChangeProposalRepositoryInterface $proposalRepository,
        private ?ClockInterface $clock = null,
    ) {
    }

    public function summarizeForFacility(
        FacilityId $facilityId,
        ?StaffId $forEmployeeStaffId,
        array $allowedAreaIds,
        bool $includeManagementMetrics,
        ?\DateTimeImmutable $referenceDate = null,
    ): ShiftChangeDashboardSummary {
        $facility = $this->facilityDirectory->findSummaryById($facilityId);
        if ($facility === null) {
            return ShiftChangeDashboardSummary::empty();
        }

        $proposals = $this->proposalRepository->findByFacility($facilityId);
        if ($proposals === []) {
            return ShiftChangeDashboardSummary::empty();
        }

        $today = ($referenceDate ?? $this->clock?->today() ?? new \DateTimeImmutable('today'))->setTime(0, 0, 0);
        $decidedCutoff = $today->modify(sprintf('-%d days', self::RECENT_DECIDED_WINDOW_DAYS));

        $incomingSwapsAwaitingConsent = 0;
        $openOwnProposals = 0;
        /** @var list<DashboardShiftChangeItem> $employeeOpenItems */
        $employeeOpenItems = [];
        /** @var list<DashboardShiftChangeItem> $employeeRecentDecidedItems */
        $employeeRecentDecidedItems = [];
        /** @var array<string, string> $approvedSwapLabelsByDateIso */
        $approvedSwapLabelsByDateIso = [];

        if ($forEmployeeStaffId !== null) {
            foreach ($proposals as $proposal) {
                $partnerStaffId = $proposal->getPartnerStaffId();
                $isInitiator = $forEmployeeStaffId->equals($proposal->getInitiatorStaffId());
                $isPartner = $partnerStaffId !== null && $forEmployeeStaffId->equals($partnerStaffId);

                if (!$isInitiator && !$isPartner) {
                    continue;
                }

                $status = $proposal->getStatus();
                $type = $proposal->getType();
                $typeLabel = $type === ShiftChangeProposalType::ShiftSwap ? 'Diensttausch' : $type->label();
                $dateLabel = $proposal->getWorkDate()->format('d.m.Y');
                if ($proposal->getPartnerWorkDate() !== null && $proposal->getPartnerWorkDateIso() !== $proposal->getWorkDateIso()) {
                    $dateLabel = sprintf('%s / %s', $proposal->getWorkDate()->format('d.m.'), $proposal->getPartnerWorkDate()->format('d.m.Y'));
                }

                if (
                    $type === ShiftChangeProposalType::ShiftSwap
                    && $status === ShiftChangeProposalStatus::PendingPartner
                    && $isPartner
                ) {
                    ++$incomingSwapsAwaitingConsent;
                }

                if ($status->isOpen() && $isInitiator) {
                    ++$openOwnProposals;
                }

                if ($status->isOpen()) {
                    $statusKey = $status === ShiftChangeProposalStatus::PendingPartner ? 'pending_partner' : 'pending_approval';
                    $statusLabel = $status === ShiftChangeProposalStatus::PendingPartner
                        ? ($isPartner ? 'Deine Zustimmung ausstehend' : 'Zustimmung ausstehend')
                        : 'Offen (Leitung)';
                    $employeeOpenItems[] = new DashboardShiftChangeItem(
                        typeLabel: $typeLabel,
                        dateLabel: $dateLabel,
                        statusKey: $statusKey,
                        statusLabel: $statusLabel,
                        sortTimestampIso: $proposal->getCreatedAt()->format(\DateTimeInterface::ATOM),
                    );
                } elseif (
                    ($status === ShiftChangeProposalStatus::Approved || $status === ShiftChangeProposalStatus::Rejected)
                    && $proposal->getDecidedAt() !== null
                    && $proposal->getDecidedAt() >= $decidedCutoff
                ) {
                    $employeeRecentDecidedItems[] = new DashboardShiftChangeItem(
                        typeLabel: $typeLabel,
                        dateLabel: $dateLabel,
                        statusKey: $status === ShiftChangeProposalStatus::Approved ? 'approved' : 'rejected',
                        statusLabel: $status === ShiftChangeProposalStatus::Approved ? 'Bewilligt' : 'Abgelehnt',
                        sortTimestampIso: $proposal->getDecidedAt()->format(\DateTimeInterface::ATOM),
                    );
                }

                if ($status === ShiftChangeProposalStatus::Approved) {
                    $pillLabel = $type === ShiftChangeProposalType::ShiftSwap ? 'Diensttausch' : 'Schichtaenderung';
                    if ($isInitiator) {
                        $approvedSwapLabelsByDateIso[$proposal->getWorkDateIso()] = $pillLabel;
                    }
                    if ($isPartner) {
                        $partnerDateIso = $proposal->getPartnerWorkDateIso() ?? $proposal->getWorkDateIso();
                        $approvedSwapLabelsByDateIso[$partnerDateIso] = $pillLabel;
                    }
                }
            }

            usort(
                $employeeOpenItems,
                static fn (DashboardShiftChangeItem $a, DashboardShiftChangeItem $b): int => strcmp($b->sortTimestampIso, $a->sortTimestampIso),
            );
            usort(
                $employeeRecentDecidedItems,
                static fn (DashboardShiftChangeItem $a, DashboardShiftChangeItem $b): int => strcmp($b->sortTimestampIso, $a->sortTimestampIso),
            );

            $employeeOpenItems = array_slice($employeeOpenItems, 0, self::MAX_ITEMS_PER_BUCKET);
            $employeeRecentDecidedItems = array_slice($employeeRecentDecidedItems, 0, self::MAX_ITEMS_PER_BUCKET);
        }

        $managementPendingProposals = 0;

        if ($includeManagementMetrics) {
            if ($allowedAreaIds === []) {
                foreach ($proposals as $proposal) {
                    if ($proposal->getStatus()->isOpen()) {
                        ++$managementPendingProposals;
                    }
                }
            } else {
                $snapshot = $this->workspaceRepository->load($facilityId, $facility->planningYear);
                if ($snapshot !== null) {
                    /** @var array<string, ?AreaId> $staffAreaById */
                    $staffAreaById = [];
                    foreach ($snapshot->staffMembers as $member) {
                        $staffAreaById[$member->id->toString()] = $member->areaId;
                    }

                    foreach ($proposals as $proposal) {
                        if (!$proposal->getStatus()->isOpen()) {
                            continue;
                        }

                        $initiatorArea = $staffAreaById[$proposal->getInitiatorStaffIdString()] ?? null;
                        if (!$this->isAreaAllowed($initiatorArea, $allowedAreaIds)) {
                            continue;
                        }

                        $partnerStaffIdString = $proposal->getPartnerStaffIdString();
                        if ($partnerStaffIdString !== null) {
                            $partnerArea = $staffAreaById[$partnerStaffIdString] ?? null;
                            if (!$this->isAreaAllowed($partnerArea, $allowedAreaIds)) {
                                continue;
                            }
                        }

                        ++$managementPendingProposals;
                    }
                }
            }
        }

        return new ShiftChangeDashboardSummary(
            employeeIncomingSwapsAwaitingConsentCount: $incomingSwapsAwaitingConsent,
            employeeOpenOwnProposalsCount: $openOwnProposals,
            managementPendingProposalsCount: $managementPendingProposals,
            employeeOpenItems: $employeeOpenItems,
            employeeRecentDecidedItems: $employeeRecentDecidedItems,
            employeeApprovedSwapLabelsByDateIso: $approvedSwapLabelsByDateIso,
        );
    }

    /**
     * @param list<AreaId> $allowedAreaIds
     */
    private function isAreaAllowed(?AreaId $areaId, array $allowedAreaIds): bool
    {
        if ($areaId === null) {
            return false;
        }

        foreach ($allowedAreaIds as $allowedAreaId) {
            if ($allowedAreaId->equals($areaId)) {
                return true;
            }
        }

        return false;
    }
}
