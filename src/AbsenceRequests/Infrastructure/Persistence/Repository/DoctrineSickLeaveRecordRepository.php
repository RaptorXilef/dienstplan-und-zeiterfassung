<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Infrastructure\Persistence\Repository;

use App\AbsenceRequests\Application\Port\SickLeaveRecordRepositoryInterface;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\SickLeaveRecordEntity;
use App\SharedKernel\Domain\FacilityId;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;

final readonly class DoctrineSickLeaveRecordRepository implements SickLeaveRecordRepositoryInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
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
            ->orderBy('s.createdAt', 'ASC')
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
            ->orderBy('s.createdAt', 'DESC')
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
