<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Infrastructure\Persistence\Repository;

use App\AbsenceRequests\Application\Port\SickLeaveRecordRepositoryInterface;
use App\AbsenceRequests\Domain\SickLeaveType;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\SickLeaveRecordEntity;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;

final readonly class DoctrineSickLeaveRecordRepository implements SickLeaveRecordRepositoryInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function findById(string $id): ?SickLeaveRecordEntity
    {
        return $this->entityManager->find(SickLeaveRecordEntity::class, $id);
    }

    public function findByIdForUpdate(string $id): ?SickLeaveRecordEntity
    {
        $query = $this->entityManager->createQueryBuilder()
            ->select('s')
            ->from(SickLeaveRecordEntity::class, 's')
            ->where('s.id = :id')
            ->setParameter('id', $id)
            ->getQuery();
        $query->setHint(Query::HINT_REFRESH, true);
        if (!$this->entityManager->getConnection()->getDatabasePlatform() instanceof SQLitePlatform) {
            $query->setLockMode(LockMode::PESSIMISTIC_WRITE);
        }

        /** @var ?SickLeaveRecordEntity $entity */
        $entity = $query->getOneOrNullResult();

        return $entity;
    }

    public function findByFacilityAndStaff(FacilityId $facilityId, StaffId $staffId): array
    {
        /** @var list<SickLeaveRecordEntity> $records */
        $records = $this->entityManager->createQueryBuilder()
            ->select('s')
            ->from(SickLeaveRecordEntity::class, 's')
            ->where('s.facilityId = :facilityId')
            ->andWhere('s.staffId = :staffId')
            ->setParameter('facilityId', $facilityId->toString())
            ->setParameter('staffId', $staffId->toString())
            ->orderBy('s.startDate', \SortDirection::Descending)
            ->addOrderBy('s.createdAt', \SortDirection::Descending)
            ->getQuery()
            ->getResult();

        return $records;
    }

    public function findActiveKarenzByFacility(FacilityId $facilityId): array
    {
        /** @var list<SickLeaveRecordEntity> $records */
        $records = $this->entityManager->createQueryBuilder()
            ->select('s')
            ->from(SickLeaveRecordEntity::class, 's')
            ->where('s.facilityId = :facilityId')
            ->andWhere('s.sickLeaveType = :karenzType')
            ->setParameter('facilityId', $facilityId->toString())
            ->setParameter('karenzType', SickLeaveType::Karenztag)
            ->orderBy('s.startDate', \SortDirection::Descending)
            ->addOrderBy('s.createdAt', \SortDirection::Descending)
            ->getQuery()
            ->getResult();

        return $records;
    }

    public function findOverlappingRange(
        FacilityId $facilityId,
        \DateTimeImmutable $fromDate,
        \DateTimeImmutable $toDate,
    ): array {
        /** @var list<SickLeaveRecordEntity> $records */
        $records = $this->entityManager->createQueryBuilder()
            ->select('s')
            ->from(SickLeaveRecordEntity::class, 's')
            ->where('s.facilityId = :facilityId')
            ->andWhere('s.startDate <= :toDate')
            ->andWhere('s.endDate >= :fromDate')
            ->setParameter('facilityId', $facilityId->toString())
            ->setParameter('fromDate', $fromDate->setTime(0, 0, 0), Types::DATE_IMMUTABLE)
            ->setParameter('toDate', $toDate->setTime(0, 0, 0), Types::DATE_IMMUTABLE)
            ->orderBy('s.createdAt', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        return $records;
    }

    public function findOverlappingForStaff(
        FacilityId $facilityId,
        StaffId $staffId,
        \DateTimeImmutable $fromDate,
        \DateTimeImmutable $toDate,
    ): array {
        /** @var list<SickLeaveRecordEntity> $records */
        $records = $this->entityManager->createQueryBuilder()
            ->select('s')
            ->from(SickLeaveRecordEntity::class, 's')
            ->where('s.facilityId = :facilityId')
            ->andWhere('s.staffId = :staffId')
            ->andWhere('s.startDate <= :toDate')
            ->andWhere('s.endDate >= :fromDate')
            ->setParameter('facilityId', $facilityId->toString())
            ->setParameter('staffId', $staffId->toString())
            ->setParameter('fromDate', $fromDate->setTime(0, 0, 0), Types::DATE_IMMUTABLE)
            ->setParameter('toDate', $toDate->setTime(0, 0, 0), Types::DATE_IMMUTABLE)
            ->orderBy('s.startDate', \SortDirection::Ascending)
            ->addOrderBy('s.createdAt', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        return $records;
    }

    public function findRecentByFacility(FacilityId $facilityId, int $limit = 30): array
    {
        /** @var list<SickLeaveRecordEntity> $records */
        $records = $this->entityManager->createQueryBuilder()
            ->select('s')
            ->from(SickLeaveRecordEntity::class, 's')
            ->where('s.facilityId = :facilityId')
            ->setParameter('facilityId', $facilityId->toString())
            ->orderBy('s.createdAt', \SortDirection::Descending)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return $records;
    }

    public function save(SickLeaveRecordEntity $record): void
    {
        $this->entityManager->persist($record);
        $this->entityManager->flush();
    }
}
