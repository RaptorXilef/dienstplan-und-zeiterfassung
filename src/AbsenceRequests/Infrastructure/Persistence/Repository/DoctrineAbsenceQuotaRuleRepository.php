<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Infrastructure\Persistence\Repository;

use App\AbsenceRequests\Application\Port\AbsenceQuotaRuleRepositoryInterface;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\AbsenceQuotaRuleEntity;
use App\SharedKernel\Domain\FacilityId;
use Doctrine\ORM\EntityManagerInterface;

final readonly class DoctrineAbsenceQuotaRuleRepository implements AbsenceQuotaRuleRepositoryInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function findById(string $id): ?AbsenceQuotaRuleEntity
    {
        return $this->entityManager->find(AbsenceQuotaRuleEntity::class, $id);
    }

    public function findByFacility(FacilityId $facilityId): array
    {
        /** @var list<AbsenceQuotaRuleEntity> $rules */
        $rules = $this->entityManager->createQueryBuilder()
            ->select('r')
            ->from(AbsenceQuotaRuleEntity::class, 'r')
            ->where('r.facilityId = :facilityId')
            ->setParameter('facilityId', $facilityId->toString())
            ->orderBy('r.startDate', \SortDirection::Ascending)
            ->addOrderBy('r.name', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        return $rules;
    }

    public function save(AbsenceQuotaRuleEntity $rule): void
    {
        $this->entityManager->persist($rule);
        $this->entityManager->flush();
    }

    public function delete(AbsenceQuotaRuleEntity $rule): void
    {
        $this->entityManager->remove($rule);
        $this->entityManager->flush();
    }
}
