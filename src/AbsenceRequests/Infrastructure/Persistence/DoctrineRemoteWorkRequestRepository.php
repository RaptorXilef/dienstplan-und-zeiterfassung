<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Infrastructure\Persistence;

use App\AbsenceRequests\Application\Port\RemoteWorkRequestRepositoryInterface;
use App\AbsenceRequests\Domain\RemoteWorkRequestStatus;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\RemoteWorkAuthorizationRequestEntity;
use App\Contracts\AbsenceRequests\RemoteWorkRequestStatusProviderInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;

final readonly class DoctrineRemoteWorkRequestRepository implements RemoteWorkRequestRepositoryInterface, RemoteWorkRequestStatusProviderInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function findById(string $id): ?RemoteWorkAuthorizationRequestEntity
    {
        $entity = $this->entityManager->find(RemoteWorkAuthorizationRequestEntity::class, $id);

        return $entity instanceof RemoteWorkAuthorizationRequestEntity ? $entity : null;
    }

    public function findByIdForUpdate(string $id): ?RemoteWorkAuthorizationRequestEntity
    {
        $query = $this->entityManager->createQueryBuilder()
            ->select('r')
            ->from(RemoteWorkAuthorizationRequestEntity::class, 'r')
            ->where('r.id = :id')
            ->setParameter('id', $id)
            ->getQuery();
        $query->setHint(Query::HINT_REFRESH, true);
        if (!$this->entityManager->getConnection()->getDatabasePlatform() instanceof SQLitePlatform) {
            $query->setLockMode(LockMode::PESSIMISTIC_WRITE);
        }

        /** @var ?RemoteWorkAuthorizationRequestEntity $entity */
        $entity = $query->getOneOrNullResult();

        return $entity;
    }

    public function findByFacility(FacilityId $facilityId): array
    {
        /** @var list<RemoteWorkAuthorizationRequestEntity> $result */
        $result = $this->entityManager->createQueryBuilder()
            ->select('r')
            ->from(RemoteWorkAuthorizationRequestEntity::class, 'r')
            ->where('r.facilityId = :facilityId')
            ->setParameter('facilityId', $facilityId->toString())
            ->orderBy('r.createdAt', \SortDirection::Descending)
            ->getQuery()
            ->getResult();

        return $result;
    }

    public function findByFacilityAndStaff(FacilityId $facilityId, StaffId $staffId): array
    {
        /** @var list<RemoteWorkAuthorizationRequestEntity> $result */
        $result = $this->entityManager->createQueryBuilder()
            ->select('r')
            ->from(RemoteWorkAuthorizationRequestEntity::class, 'r')
            ->where('r.facilityId = :facilityId')
            ->andWhere('r.staffId = :staffId')
            ->setParameter('facilityId', $facilityId->toString())
            ->setParameter('staffId', $staffId->toString())
            ->orderBy('r.createdAt', \SortDirection::Descending)
            ->getQuery()
            ->getResult();

        return $result;
    }

    public function hasPendingForStaff(FacilityId $facilityId, StaffId $staffId): bool
    {
        $count = (int) $this->entityManager->createQueryBuilder()
            ->select('COUNT(r.id)')
            ->from(RemoteWorkAuthorizationRequestEntity::class, 'r')
            ->where('r.facilityId = :facilityId')
            ->andWhere('r.staffId = :staffId')
            ->andWhere('r.status = :status')
            ->setParameter('facilityId', $facilityId->toString())
            ->setParameter('staffId', $staffId->toString())
            ->setParameter('status', RemoteWorkRequestStatus::Pending)
            ->getQuery()
            ->getSingleScalarResult();

        return $count > 0;
    }

    public function hasPendingRequest(FacilityId $facilityId, StaffId $staffId): bool
    {
        return $this->hasPendingForStaff($facilityId, $staffId);
    }

    public function countPendingForFacility(FacilityId $facilityId): int
    {
        return (int) $this->entityManager->createQueryBuilder()
            ->select('COUNT(r.id)')
            ->from(RemoteWorkAuthorizationRequestEntity::class, 'r')
            ->where('r.facilityId = :facilityId')
            ->andWhere('r.status = :status')
            ->setParameter('facilityId', $facilityId->toString())
            ->setParameter('status', RemoteWorkRequestStatus::Pending)
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function save(RemoteWorkAuthorizationRequestEntity $entity): void
    {
        $this->entityManager->persist($entity);
        $this->entityManager->flush();
    }
}
