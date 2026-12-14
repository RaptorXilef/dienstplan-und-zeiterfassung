<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Infrastructure\Persistence;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilityStorageMode;
use App\Contracts\ShiftPlanning\ShiftChangeDashboardProviderInterface;
use App\Contracts\ShiftPlanning\ShiftChangeDashboardSummary;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\ShiftPlanning\Application\ChangeProposal\ShiftChangeProposalRepositoryInterface;
use App\ShiftPlanning\Domain\ChangeProposal\ShiftChangeProposalStatus;
use App\ShiftPlanning\Domain\ChangeProposal\ShiftChangeProposalType;

final readonly class DoctrineShiftChangeDashboardProvider implements ShiftChangeDashboardProviderInterface
{
    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private PlanningWorkspaceRepositoryInterface $workspaceRepository,
        private ShiftChangeProposalRepositoryInterface $proposalRepository,
    ) {
    }

    public function summarizeForFacility(
        FacilityId $facilityId,
        ?StaffId $forEmployeeStaffId,
        array $allowedAreaIds,
        bool $includeManagementMetrics,
    ): ShiftChangeDashboardSummary {
        $facility = $this->facilityDirectory->findSummaryById($facilityId);
        if ($facility === null || $facility->storageMode !== FacilityStorageMode::Database) {
            return ShiftChangeDashboardSummary::empty();
        }

        $proposals = $this->proposalRepository->findByFacility($facilityId);
        if ($proposals === []) {
            return ShiftChangeDashboardSummary::empty();
        }

        $incomingSwapsAwaitingConsent = 0;
        $openOwnProposals = 0;

        if ($forEmployeeStaffId !== null) {
            foreach ($proposals as $proposal) {
                $partnerStaffId = $proposal->getPartnerStaffId();
                if (
                    $proposal->getType() === ShiftChangeProposalType::ShiftSwap
                    && $proposal->getStatus() === ShiftChangeProposalStatus::PendingPartner
                    && $partnerStaffId !== null
                    && $forEmployeeStaffId->equals($partnerStaffId)
                ) {
                    ++$incomingSwapsAwaitingConsent;
                }

                if ($proposal->getStatus()->isOpen() && $forEmployeeStaffId->equals($proposal->getInitiatorStaffId())) {
                    ++$openOwnProposals;
                }
            }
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
