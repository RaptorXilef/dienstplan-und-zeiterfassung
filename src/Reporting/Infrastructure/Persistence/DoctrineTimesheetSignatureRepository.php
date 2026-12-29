<?php

declare(strict_types=1);

namespace App\Reporting\Infrastructure\Persistence;

use App\Contracts\Reporting\TimesheetSignaturePresenceLookupInterface;
use App\Reporting\Application\Port\DuplicateTimesheetSignatureRevisionException;
use App\Reporting\Application\Port\TimesheetSignatureRepositoryInterface;
use App\Reporting\Infrastructure\Persistence\Entity\TimesheetSignatureEntity;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use Doctrine\Bundle\DoctrineBundle\Registry;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class DoctrineTimesheetSignatureRepository implements TimesheetSignatureRepositoryInterface, TimesheetSignaturePresenceLookupInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        #[Autowire(service: 'doctrine')]
        private ?Registry $managerRegistry = null,
    ) {
    }

    private function em(): EntityManagerInterface
    {
        if ($this->managerRegistry !== null) {
            $manager = $this->managerRegistry->getManager();
            if ($manager instanceof EntityManagerInterface) {
                return $manager;
            }
        }

        return $this->entityManager;
    }

    public function findActiveForMonth(
        FacilityId $facilityId,
        StaffId $staffId,
        int $year,
        int $month,
    ): ?TimesheetSignatureEntity {
        return $this->queryActiveForMonth($facilityId, $staffId, $year, $month, forUpdate: false);
    }

    public function findActiveForMonthForUpdate(
        FacilityId $facilityId,
        StaffId $staffId,
        int $year,
        int $month,
    ): ?TimesheetSignatureEntity {
        return $this->queryActiveForMonth($facilityId, $staffId, $year, $month, forUpdate: true);
    }

    public function runInTransaction(callable $operation): mixed
    {
        $connection = $this->em()->getConnection();
        $connection->beginTransaction();

        try {
            $result = $operation();
            $connection->commit();

            return $result;
        } catch (\Throwable $exception) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }

            throw $exception;
        }
    }

    private function queryActiveForMonth(
        FacilityId $facilityId,
        StaffId $staffId,
        int $year,
        int $month,
        bool $forUpdate,
    ): ?TimesheetSignatureEntity {
        $em = $this->em();
        $query = $em->createQueryBuilder()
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
            ->getQuery();

        if ($forUpdate && !$em->getConnection()->getDatabasePlatform() instanceof SQLitePlatform) {
            $query->setLockMode(LockMode::PESSIMISTIC_WRITE);
        }

        $result = $query->getOneOrNullResult();

        return $result instanceof TimesheetSignatureEntity ? $result : null;
    }

    public function findByRevisionForMonth(
        FacilityId $facilityId,
        StaffId $staffId,
        int $year,
        int $month,
        int $revision,
    ): ?TimesheetSignatureEntity {
        $result = $this->em()->createQueryBuilder()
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
        $rows = $this->em()->createQueryBuilder()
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
        $rows = $this->em()->createQueryBuilder()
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

        $qb = $this->em()->createQueryBuilder()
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

    public function hasAnySignatureForStaff(FacilityId $facilityId, StaffId $staffId): bool
    {
        $count = (int) $this->em()->createQueryBuilder()
            ->select('COUNT(s.id)')
            ->from(TimesheetSignatureEntity::class, 's')
            ->where('s.facilityId = :facilityId')
            ->andWhere('s.staffId = :staffId')
            ->setParameter('facilityId', $facilityId->toString())
            ->setParameter('staffId', $staffId->toString())
            ->getQuery()
            ->getSingleScalarResult();

        return $count > 0;
    }

    public function findAllActiveForStaff(
        FacilityId $facilityId,
        StaffId $staffId,
    ): array {
        /** @var list<TimesheetSignatureEntity> $rows */
        $rows = $this->em()->createQueryBuilder()
            ->select('s')
            ->from(TimesheetSignatureEntity::class, 's')
            ->where('s.facilityId = :facilityId')
            ->andWhere('s.staffId = :staffId')
            ->andWhere('s.supersededAt IS NULL')
            ->orderBy('s.year', \SortDirection::Ascending)
            ->addOrderBy('s.month', \SortDirection::Ascending)
            ->addOrderBy('s.revision', \SortDirection::Descending)
            ->setParameter('facilityId', $facilityId->toString())
            ->setParameter('staffId', $staffId->toString())
            ->getQuery()
            ->getResult();

        $deduped = [];
        foreach ($rows as $row) {
            $key = sprintf('%04d-%02d', $row->getYear(), $row->getMonth());
            $deduped[$key] ??= $row;
        }

        return array_values($deduped);
    }

    public function findAllActiveForFacility(
        FacilityId $facilityId,
    ): array {
        /** @var list<TimesheetSignatureEntity> $rows */
        $rows = $this->em()->createQueryBuilder()
            ->select('s')
            ->from(TimesheetSignatureEntity::class, 's')
            ->where('s.facilityId = :facilityId')
            ->andWhere('s.supersededAt IS NULL')
            ->orderBy('s.year', \SortDirection::Ascending)
            ->addOrderBy('s.month', \SortDirection::Ascending)
            ->addOrderBy('s.revision', \SortDirection::Descending)
            ->setParameter('facilityId', $facilityId->toString())
            ->getQuery()
            ->getResult();

        $deduped = [];
        foreach ($rows as $row) {
            $key = sprintf('%s:%04d-%02d', $row->getStaffIdString(), $row->getYear(), $row->getMonth());
            $deduped[$key] ??= $row;
        }

        return array_values($deduped);
    }

    public function save(TimesheetSignatureEntity $signature): void
    {
        $em = $this->em();
        try {
            $em->persist($signature);
            $em->flush();
        } catch (UniqueConstraintViolationException $exception) {
            if ($this->managerRegistry !== null) {
                $this->managerRegistry->resetManager();
            } elseif ($em->isOpen()) {
                $em->detach($signature);
            }

            throw new DuplicateTimesheetSignatureRevisionException('Diese Unterschriften-Revision wurde zeitgleich bereits gespeichert.', previous: $exception);
        }
    }
}
