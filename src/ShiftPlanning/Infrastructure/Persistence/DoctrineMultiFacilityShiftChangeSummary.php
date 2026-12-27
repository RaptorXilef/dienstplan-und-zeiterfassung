<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Infrastructure\Persistence;

use App\Contracts\ShiftPlanning\MultiFacilityShiftChangeSummaryInterface;
use App\SharedKernel\Domain\FacilityId;
use App\ShiftPlanning\Domain\ChangeProposal\ShiftChangeProposalStatus;
use App\ShiftPlanning\Infrastructure\Persistence\Entity\ShiftChangeProposalEntity;
use Doctrine\ORM\EntityManagerInterface;

final readonly class DoctrineMultiFacilityShiftChangeSummary implements MultiFacilityShiftChangeSummaryInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function countOpenByFacilities(array $facilityIds): array
    {
        if ($facilityIds === []) {
            return [];
        }

        $idStrings = array_values(array_unique(array_map(
            static fn (FacilityId $id): string => $id->toString(),
            $facilityIds,
        )));

        /** @var list<array{facilityId: string, totalCount: int|string}> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('p.facilityId AS facilityId, COUNT(p.id) AS totalCount')
            ->from(ShiftChangeProposalEntity::class, 'p')
            ->where('p.facilityId IN (:facilityIds)')
            ->andWhere('p.status IN (:openStatuses)')
            ->groupBy('p.facilityId')
            ->setParameter('facilityIds', $idStrings)
            ->setParameter('openStatuses', [
                ShiftChangeProposalStatus::PendingPartner,
                ShiftChangeProposalStatus::PendingApproval,
            ])
            ->getQuery()
            ->getArrayResult();

        $counts = [];
        foreach ($idStrings as $facilityIdString) {
            $counts[$facilityIdString] = 0;
        }
        foreach ($rows as $row) {
            $counts[$row['facilityId']] = (int) $row['totalCount'];
        }

        return $counts;
    }
}
