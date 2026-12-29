<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Application\ChangeProposal;

use App\SharedKernel\Domain\FacilityId;
use App\ShiftPlanning\Infrastructure\Persistence\Entity\ShiftChangeProposalEntity;

interface ShiftChangeProposalRepositoryInterface
{
    public function save(ShiftChangeProposalEntity $proposal): void;

    public function findById(FacilityId $facilityId, string $proposalId): ?ShiftChangeProposalEntity;

    public function findByIdForUpdate(FacilityId $facilityId, string $proposalId): ?ShiftChangeProposalEntity;

    /**
     * @return list<ShiftChangeProposalEntity>
     */
    public function findByFacility(FacilityId $facilityId): array;

    public function flush(): void;
}
