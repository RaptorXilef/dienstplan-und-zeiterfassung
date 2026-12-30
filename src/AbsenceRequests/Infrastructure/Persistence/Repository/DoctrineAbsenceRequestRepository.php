<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Infrastructure\Persistence\Repository;

use App\AbsenceRequests\Application\Port\AbsenceRequestRepositoryInterface;
use App\AbsenceRequests\Domain\AbsenceRequestStatus;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\AbsenceRequestEntity;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;

final readonly class DoctrineAbsenceRequestRepository implements AbsenceRequestRepositoryInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function findById(string $id): ?AbsenceRequestEntity
    {
        return $this->entityManager->find(AbsenceRequestEntity::class, $id);
    }

    public function findByIdForUpdate(string $id): ?AbsenceRequestEntity
    {
        $query = $this->entityManager->createQueryBuilder()
            ->select('r')
            ->from(AbsenceRequestEntity::class, 'r')
            ->where('r.id = :id')
            ->setParameter('id', $id)
            ->getQuery();
        $query->setHint(Query::HINT_REFRESH, true);
        if (!$this->entityManager->getConnection()->getDatabasePlatform() instanceof SQLitePlatform) {
            $query->setLockMode(LockMode::PESSIMISTIC_WRITE);
        }

        /** @var ?AbsenceRequestEntity $entity */
        $entity = $query->getOneOrNullResult();

        return $entity;
    }

    public function findByFacility(FacilityId $facilityId): array
    {
        /** @var list<AbsenceRequestEntity> $requests */
        $requests = $this->entityManager->createQueryBuilder()
            ->select('r')
            ->from(AbsenceRequestEntity::class, 'r')
            ->where('r.facilityId = :facilityId')
            ->setParameter('facilityId', $facilityId->toString())
            ->orderBy('r.createdAt', \SortDirection::Descending)
            ->addOrderBy('r.id', \SortDirection::Descending)
            ->getQuery()
            ->getResult();

        return $requests;
    }

    public function findByFacilityAndStaff(FacilityId $facilityId, StaffId $staffId): array
    {
        /** @var list<AbsenceRequestEntity> $requests */
        $requests = $this->entityManager->createQueryBuilder()
            ->select('r')
            ->from(AbsenceRequestEntity::class, 'r')
            ->where('r.facilityId = :facilityId')
            ->andWhere('r.staffId = :staffId')
            ->setParameter('facilityId', $facilityId->toString())
            ->setParameter('staffId', $staffId->toString())
            ->orderBy('r.createdAt', \SortDirection::Descending)
            ->addOrderBy('r.id', \SortDirection::Descending)
            ->getQuery()
            ->getResult();

        return $requests;
    }

    public function findApprovedOverlappingRange(
        FacilityId $facilityId,
        \DateTimeImmutable $fromDate,
        \DateTimeImmutable $toDate,
    ): array {
        return $this->findOverlappingRangeByStatuses(
            facilityId: $facilityId,
            fromDate: $fromDate,
            toDate: $toDate,
            statuses: [AbsenceRequestStatus::Approved, AbsenceRequestStatus::CancellationRequested],
        );
    }

    public function findOverlappingRangeByStatuses(
        FacilityId $facilityId,
        \DateTimeImmutable $fromDate,
        \DateTimeImmutable $toDate,
        array $statuses,
    ): array {
        if ($statuses === []) {
            return [];
        }

        /** @var list<AbsenceRequestEntity> $requests */
        $requests = $this->entityManager->createQueryBuilder()
            ->select('r')
            ->from(AbsenceRequestEntity::class, 'r')
            ->where('r.facilityId = :facilityId')
            ->andWhere('r.status IN (:statuses)')
            ->andWhere('r.startDate <= :toDate')
            ->andWhere('r.endDate >= :fromDate')
            ->setParameter('facilityId', $facilityId->toString())
            ->setParameter('statuses', $statuses)
            ->setParameter('fromDate', $fromDate->setTime(0, 0, 0), Types::DATE_IMMUTABLE)
            ->setParameter('toDate', $toDate->setTime(0, 0, 0), Types::DATE_IMMUTABLE)
            ->orderBy('r.startDate', \SortDirection::Ascending)
            ->addOrderBy('r.createdAt', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        return $requests;
    }

    public function findActiveOverlappingForStaff(
        FacilityId $facilityId,
        StaffId $staffId,
        \DateTimeImmutable $fromDate,
        \DateTimeImmutable $toDate,
    ): array {
        /** @var list<AbsenceRequestEntity> $requests */
        $requests = $this->entityManager->createQueryBuilder()
            ->select('r')
            ->from(AbsenceRequestEntity::class, 'r')
            ->where('r.facilityId = :facilityId')
            ->andWhere('r.staffId = :staffId')
            ->andWhere('r.status IN (:statuses)')
            ->andWhere('r.startDate <= :toDate')
            ->andWhere('r.endDate >= :fromDate')
            ->setParameter('facilityId', $facilityId->toString())
            ->setParameter('staffId', $staffId->toString())
            ->setParameter('statuses', [
                AbsenceRequestStatus::Pending,
                AbsenceRequestStatus::Approved,
                AbsenceRequestStatus::CancellationRequested,
            ])
            ->setParameter('fromDate', $fromDate->setTime(0, 0, 0), Types::DATE_IMMUTABLE)
            ->setParameter('toDate', $toDate->setTime(0, 0, 0), Types::DATE_IMMUTABLE)
            ->orderBy('r.startDate', \SortDirection::Ascending)
            ->addOrderBy('r.createdAt', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        return $requests;
    }

    public function save(AbsenceRequestEntity $request): void
    {
        $this->entityManager->persist($request);
        $this->entityManager->flush();
    }
}
