<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Infrastructure\Persistence\Repository;

use App\SharedKernel\Domain\FacilityId;
use App\ShiftPlanning\Application\ChangeProposal\ShiftChangeProposalRepositoryInterface;
use App\ShiftPlanning\Infrastructure\Persistence\Entity\ShiftChangeProposalEntity;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;

final readonly class DoctrineShiftChangeProposalRepository implements ShiftChangeProposalRepositoryInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function save(ShiftChangeProposalEntity $proposal): void
    {
        $this->entityManager->persist($proposal);
    }

    public function findById(FacilityId $facilityId, string $proposalId): ?ShiftChangeProposalEntity
    {
        /** @var ?ShiftChangeProposalEntity $entity */
        $entity = $this->entityManager->getRepository(ShiftChangeProposalEntity::class)->findOneBy([
            'id' => $proposalId,
            'facilityId' => $facilityId->toString(),
        ]);

        return $entity;
    }

    public function findByIdForUpdate(FacilityId $facilityId, string $proposalId): ?ShiftChangeProposalEntity
    {
        $query = $this->entityManager->createQueryBuilder()
            ->select('p')
            ->from(ShiftChangeProposalEntity::class, 'p')
            ->where('p.id = :id')
            ->andWhere('p.facilityId = :facilityId')
            ->setParameter('id', $proposalId)
            ->setParameter('facilityId', $facilityId->toString())
            ->getQuery();
        $query->setHint(Query::HINT_REFRESH, true);
        if (!$this->entityManager->getConnection()->getDatabasePlatform() instanceof SQLitePlatform) {
            $query->setLockMode(LockMode::PESSIMISTIC_WRITE);
        }

        /** @var ?ShiftChangeProposalEntity $entity */
        $entity = $query->getOneOrNullResult();

        return $entity;
    }

    public function findByFacility(FacilityId $facilityId): array
    {
        /** @var list<ShiftChangeProposalEntity> $entities */
        $entities = $this->entityManager->getRepository(ShiftChangeProposalEntity::class)->findBy(
            ['facilityId' => $facilityId->toString()],
            ['createdAt' => 'DESC', 'id' => 'DESC'],
        );

        return $entities;
    }

    public function flush(): void
    {
        $this->entityManager->flush();
    }
}
