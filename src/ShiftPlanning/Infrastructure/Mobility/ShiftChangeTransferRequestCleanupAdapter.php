<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Infrastructure\Mobility;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Workspace\StaffTransferRequestCleanupInterface;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\ShiftPlanning\Application\ChangeProposal\ShiftChangeProposalRepositoryInterface;

final readonly class ShiftChangeTransferRequestCleanupAdapter implements StaffTransferRequestCleanupInterface
{
    public function __construct(
        private ShiftChangeProposalRepositoryInterface $proposalRepository,
        private ClockInterface $clock,
    ) {
    }

    public function handleSourceFacilityTransfer(
        FacilityId $sourceFacilityId,
        StaffId $sourceStaffId,
        string $effectiveDateIso,
        AuthenticatedActorInterface $actor,
    ): int {
        $now = $this->clock->now();
        $staffIdString = $sourceStaffId->toString();
        $cancelledCount = 0;

        foreach ($this->proposalRepository->findByFacility($sourceFacilityId) as $proposal) {
            if (!$proposal->getStatus()->isOpen()) {
                continue;
            }

            $involvesStaff = $proposal->getInitiatorStaffIdString() === $staffIdString
                || $proposal->getPartnerStaffIdString() === $staffIdString;
            if (!$involvesStaff) {
                continue;
            }

            $workDateIso = $proposal->getWorkDateIso();
            $partnerWorkDateIso = $proposal->getPartnerWorkDateIso();
            $isOnOrAfterEffective = $workDateIso >= $effectiveDateIso
                || ($partnerWorkDateIso !== null && $partnerWorkDateIso >= $effectiveDateIso);
            if (!$isOnOrAfterEffective) {
                continue;
            }

            $proposal->cancel($now);
            $this->proposalRepository->save($proposal);
            ++$cancelledCount;
        }

        if ($cancelledCount > 0) {
            $this->proposalRepository->flush();
        }

        return $cancelledCount;
    }
}
