<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Infrastructure\Persistence\Repository;

use App\AbsenceRequests\Application\Port\TimeCorrectionRequestRepositoryInterface;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\TimeCorrectionRequestEntity;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use Doctrine\ORM\EntityManagerInterface;

final readonly class DoctrineTimeCorrectionRequestRepository implements TimeCorrectionRequestRepositoryInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function findById(string $id): ?TimeCorrectionRequestEntity
    {
        return $this->entityManager->find(TimeCorrectionRequestEntity::class, $id);
    }

    public function findByFacility(FacilityId $facilityId): array
    {
        /** @var list<TimeCorrectionRequestEntity> $requests */
        $requests = $this->entityManager->createQueryBuilder()
            ->select('t')
            ->from(TimeCorrectionRequestEntity::class, 't')
            ->where('t.facilityId = :facilityId')
            ->setParameter('facilityId', $facilityId->toString())
            ->orderBy('t.createdAt', \SortDirection::Descending)
            ->addOrderBy('t.id', \SortDirection::Descending)
            ->getQuery()
            ->getResult();

        return $requests;
    }

    public function findByFacilityAndStaff(FacilityId $facilityId, StaffId $staffId): array
    {
        /** @var list<TimeCorrectionRequestEntity> $requests */
        $requests = $this->entityManager->createQueryBuilder()
            ->select('t')
            ->from(TimeCorrectionRequestEntity::class, 't')
            ->where('t.facilityId = :facilityId')
            ->andWhere('t.staffId = :staffId')
            ->setParameter('facilityId', $facilityId->toString())
            ->setParameter('staffId', $staffId->toString())
            ->orderBy('t.createdAt', \SortDirection::Descending)
            ->addOrderBy('t.id', \SortDirection::Descending)
            ->getQuery()
            ->getResult();

        return $requests;
    }

    public function save(TimeCorrectionRequestEntity $request): void
    {
        $this->entityManager->persist($request);
        $this->entityManager->flush();
    }
}
