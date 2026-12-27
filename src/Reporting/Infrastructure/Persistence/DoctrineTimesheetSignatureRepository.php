<?php

declare(strict_types=1);

namespace App\Reporting\Infrastructure\Persistence;

use App\Reporting\Application\Port\TimesheetSignatureRepositoryInterface;
use App\Reporting\Infrastructure\Persistence\Entity\TimesheetSignatureEntity;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use Doctrine\ORM\EntityManagerInterface;

final readonly class DoctrineTimesheetSignatureRepository implements TimesheetSignatureRepositoryInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function findActiveForMonth(
        FacilityId $facilityId,
        StaffId $staffId,
        int $year,
        int $month,
    ): ?TimesheetSignatureEntity {
        $result = $this->entityManager->createQueryBuilder()
            ->select('s')
            ->from(TimesheetSignatureEntity::class, 's')
            ->where('s.facilityId = :facilityId')
            ->andWhere('s.staffId = :staffId')
            ->andWhere('s.year = :year')
            ->andWhere('s.month = :month')
            ->andWhere('s.supersededAt IS NULL')
            ->orderBy('s.revision', \SortDirection::Descending)
            ->setMaxResults(1)
            ->setParameter('facilityId', $facilityId->toString())
            ->setParameter('staffId', $staffId->toString())
            ->setParameter('year', $year)
            ->setParameter('month', $month)
            ->getQuery()
            ->getOneOrNullResult();

        return $result instanceof TimesheetSignatureEntity ? $result : null;
    }

    public function findByRevisionForMonth(
        FacilityId $facilityId,
        StaffId $staffId,
        int $year,
        int $month,
        int $revision,
    ): ?TimesheetSignatureEntity {
        $result = $this->entityManager->createQueryBuilder()
            ->select('s')
            ->from(TimesheetSignatureEntity::class, 's')
            ->where('s.facilityId = :facilityId')
            ->andWhere('s.staffId = :staffId')
            ->andWhere('s.year = :year')
            ->andWhere('s.month = :month')
            ->andWhere('s.revision = :revision')
            ->setMaxResults(1)
            ->setParameter('facilityId', $facilityId->toString())
            ->setParameter('staffId', $staffId->toString())
            ->setParameter('year', $year)
            ->setParameter('month', $month)
            ->setParameter('revision', $revision)
            ->getQuery()
            ->getOneOrNullResult();

        return $result instanceof TimesheetSignatureEntity ? $result : null;
    }

    public function findAllForMonth(
        FacilityId $facilityId,
        StaffId $staffId,
        int $year,
        int $month,
    ): array {
        /** @var list<TimesheetSignatureEntity> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('s')
            ->from(TimesheetSignatureEntity::class, 's')
            ->where('s.facilityId = :facilityId')
            ->andWhere('s.staffId = :staffId')
            ->andWhere('s.year = :year')
            ->andWhere('s.month = :month')
            ->orderBy('s.revision', \SortDirection::Descending)
            ->setParameter('facilityId', $facilityId->toString())
            ->setParameter('staffId', $staffId->toString())
            ->setParameter('year', $year)
            ->setParameter('month', $month)
            ->getQuery()
            ->getResult();

        return $rows;
    }

    public function findActiveForFacilityMonth(
        FacilityId $facilityId,
        int $year,
        int $month,
    ): array {
        /** @var list<TimesheetSignatureEntity> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('s')
            ->from(TimesheetSignatureEntity::class, 's')
            ->where('s.facilityId = :facilityId')
            ->andWhere('s.year = :year')
            ->andWhere('s.month = :month')
            ->andWhere('s.supersededAt IS NULL')
            ->orderBy('s.revision', \SortDirection::Descending)
            ->setParameter('facilityId', $facilityId->toString())
            ->setParameter('year', $year)
            ->setParameter('month', $month)
            ->getQuery()
            ->getResult();

        $byStaff = [];
        foreach ($rows as $row) {
            $staffKey = $row->getStaffIdString();
            $byStaff[$staffKey] ??= $row;
        }

        return $byStaff;
    }

    public function findActiveForStaffMonths(
        FacilityId $facilityId,
        StaffId $staffId,
        array $yearMonths,
    ): array {
        if ($yearMonths === []) {
            return [];
        }

        $qb = $this->entityManager->createQueryBuilder()
            ->select('s')
            ->from(TimesheetSignatureEntity::class, 's')
            ->where('s.facilityId = :facilityId')
            ->andWhere('s.staffId = :staffId')
            ->andWhere('s.supersededAt IS NULL')
            ->orderBy('s.revision', \SortDirection::Descending)
            ->setParameter('facilityId', $facilityId->toString())
            ->setParameter('staffId', $staffId->toString());

        $orX = $qb->expr()->orX();
        foreach ($yearMonths as $index => $yearMonth) {
            $orX->add(sprintf('(s.year = :year_%d AND s.month = :month_%d)', $index, $index));
            $qb->setParameter('year_'.$index, $yearMonth['year']);
            $qb->setParameter('month_'.$index, $yearMonth['month']);
        }
        $qb->andWhere($orX);

        /** @var list<TimesheetSignatureEntity> $rows */
        $rows = $qb->getQuery()->getResult();

        $byMonth = [];
        foreach ($rows as $row) {
            $key = sprintf('%04d-%02d', $row->getYear(), $row->getMonth());
            $byMonth[$key] ??= $row;
        }

        return $byMonth;
    }

    public function save(TimesheetSignatureEntity $signature): void
    {
        $this->entityManager->persist($signature);
        $this->entityManager->flush();
    }
}
