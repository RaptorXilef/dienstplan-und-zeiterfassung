<?php

declare(strict_types=1);

namespace App\TimeTracking\Infrastructure\Persistence;

use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\TimeTracking\Application\Port\DuplicateTimeRecordException;
use App\TimeTracking\Application\Port\TimeRecordRepositoryInterface;
use App\TimeTracking\Domain\PunchSessionStatus;
use App\TimeTracking\Domain\TimeEntryConfirmationStatus;
use App\TimeTracking\Infrastructure\Persistence\Entity\TimeRecordEntity;
use Doctrine\Bundle\DoctrineBundle\Registry;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class DoctrineTimeRecordRepository implements TimeRecordRepositoryInterface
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

    public function findById(string $id): ?TimeRecordEntity
    {
        return $this->em()->find(TimeRecordEntity::class, $id);
    }

    public function findByFacilityStaffAndDate(
        FacilityId $facilityId,
        StaffId $staffId,
        \DateTimeImmutable $workDate,
    ): ?TimeRecordEntity {
        return $this->queryByFacilityStaffAndDate($facilityId, $staffId, $workDate, forUpdate: false);
    }

    public function findByFacilityStaffAndDateForUpdate(
        FacilityId $facilityId,
        StaffId $staffId,
        \DateTimeImmutable $workDate,
    ): ?TimeRecordEntity {
        return $this->queryByFacilityStaffAndDate($facilityId, $staffId, $workDate, forUpdate: true);
    }

    public function lockForUpdate(TimeRecordEntity $record): void
    {
        $em = $this->em();
        if (!$em->getConnection()->getDatabasePlatform() instanceof SQLitePlatform) {
            $em->lock($record, LockMode::PESSIMISTIC_WRITE);
        }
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

    private function queryByFacilityStaffAndDate(
        FacilityId $facilityId,
        StaffId $staffId,
        \DateTimeImmutable $workDate,
        bool $forUpdate,
    ): ?TimeRecordEntity {
        $normalizedDate = $workDate->setTime(0, 0, 0);
        $em = $this->em();

        $query = $em->createQueryBuilder()
            ->select('r')
            ->from(TimeRecordEntity::class, 'r')
            ->where('r.facilityId = :facilityId')
            ->andWhere('r.staffId = :staffId')
            ->andWhere('r.workDate = :workDate')
            ->setParameter('facilityId', $facilityId->toString())
            ->setParameter('staffId', $staffId->toString())
            ->setParameter('workDate', $normalizedDate, Types::DATE_IMMUTABLE)
            ->getQuery();

        if ($forUpdate && !$em->getConnection()->getDatabasePlatform() instanceof SQLitePlatform) {
            $query->setLockMode(LockMode::PESSIMISTIC_WRITE);
        }

        /** @var TimeRecordEntity|null $record */
        $record = $query->getOneOrNullResult();

        return $record;
    }

    public function findByFacilityAndStaffInRange(
        FacilityId $facilityId,
        StaffId $staffId,
        \DateTimeImmutable $fromDate,
        \DateTimeImmutable $toDate,
    ): array {
        /** @var list<TimeRecordEntity> $records */
        $records = $this->em()->createQueryBuilder()
            ->select('r')
            ->from(TimeRecordEntity::class, 'r')
            ->where('r.facilityId = :facilityId')
            ->andWhere('r.staffId = :staffId')
            ->andWhere('r.workDate >= :fromDate')
            ->andWhere('r.workDate <= :toDate')
            ->setParameter('facilityId', $facilityId->toString())
            ->setParameter('staffId', $staffId->toString())
            ->setParameter('fromDate', $fromDate->setTime(0, 0, 0), Types::DATE_IMMUTABLE)
            ->setParameter('toDate', $toDate->setTime(0, 0, 0), Types::DATE_IMMUTABLE)
            ->orderBy('r.workDate', \SortDirection::Descending)
            ->getQuery()
            ->getResult();

        return $records;
    }

    public function findPendingOrDisputedForStaff(
        FacilityId $facilityId,
        StaffId $staffId,
    ): array {
        /** @var list<TimeRecordEntity> $records */
        $records = $this->em()->createQueryBuilder()
            ->select('r')
            ->from(TimeRecordEntity::class, 'r')
            ->where('r.facilityId = :facilityId')
            ->andWhere('r.staffId = :staffId')
            ->andWhere('r.confirmationStatus IN (:statuses)')
            ->setParameter('facilityId', $facilityId->toString())
            ->setParameter('staffId', $staffId->toString())
            ->setParameter('statuses', [
                TimeEntryConfirmationStatus::PendingEmployeeConfirmation,
                TimeEntryConfirmationStatus::DisputedByEmployee,
            ])
            ->orderBy('r.workDate', \SortDirection::Descending)
            ->getQuery()
            ->getResult();

        return $records;
    }

    /**
     * @return list<TimeRecordEntity>
     */
    public function findPendingOrDisputedByFacility(FacilityId $facilityId): array
    {
        /** @var list<TimeRecordEntity> $records */
        $records = $this->em()->createQueryBuilder()
            ->select('r')
            ->from(TimeRecordEntity::class, 'r')
            ->where('r.facilityId = :facilityId')
            ->andWhere('r.confirmationStatus IN (:statuses)')
            ->setParameter('facilityId', $facilityId->toString())
            ->setParameter('statuses', [
                TimeEntryConfirmationStatus::PendingEmployeeConfirmation,
                TimeEntryConfirmationStatus::DisputedByEmployee,
            ])
            ->orderBy('r.workDate', \SortDirection::Descending)
            ->getQuery()
            ->getResult();

        return $records;
    }

    public function findByFacilityInRange(
        FacilityId $facilityId,
        \DateTimeImmutable $fromDate,
        \DateTimeImmutable $toDate,
    ): array {
        /** @var list<TimeRecordEntity> $records */
        $records = $this->em()->createQueryBuilder()
            ->select('r')
            ->from(TimeRecordEntity::class, 'r')
            ->where('r.facilityId = :facilityId')
            ->andWhere('r.workDate >= :fromDate')
            ->andWhere('r.workDate <= :toDate')
            ->setParameter('facilityId', $facilityId->toString())
            ->setParameter('fromDate', $fromDate->setTime(0, 0, 0), Types::DATE_IMMUTABLE)
            ->setParameter('toDate', $toDate->setTime(0, 0, 0), Types::DATE_IMMUTABLE)
            ->orderBy('r.workDate', \SortDirection::Descending)
            ->addOrderBy('r.staffId', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        return $records;
    }

    public function findCheckedOutByFacilityInDateRange(
        FacilityId $facilityId,
        \DateTimeImmutable $fromDate,
        \DateTimeImmutable $toDate,
    ): array {
        // Include ($fromDate - 1 day) so overnight shifts starting on the preceding evening
        // (e.g. 31.12. 20:00 -> 01.01. 04:30) contribute their 00:00-04:30 spillover slice to $fromDate.
        $queryFrom = $fromDate->setTime(0, 0, 0)->modify('-1 day');
        $queryTo = $toDate->setTime(0, 0, 0);

        /** @var list<TimeRecordEntity> $records */
        $records = $this->em()->createQueryBuilder()
            ->select('r')
            ->from(TimeRecordEntity::class, 'r')
            ->where('r.facilityId = :facilityId')
            ->andWhere('r.status = :status')
            ->andWhere('r.workDate >= :fromDate')
            ->andWhere('r.workDate <= :toDate')
            ->setParameter('facilityId', $facilityId->toString())
            ->setParameter('status', PunchSessionStatus::CheckedOut)
            ->setParameter('fromDate', $queryFrom, Types::DATE_IMMUTABLE)
            ->setParameter('toDate', $queryTo, Types::DATE_IMMUTABLE)
            ->orderBy('r.workDate', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        return $records;
    }

    public function findOpenBeforeDateForStaff(
        FacilityId $facilityId,
        StaffId $staffId,
        \DateTimeImmutable $beforeDate,
    ): array {
        /** @var list<TimeRecordEntity> $records */
        $records = $this->em()->createQueryBuilder()
            ->select('r')
            ->from(TimeRecordEntity::class, 'r')
            ->where('r.facilityId = :facilityId')
            ->andWhere('r.staffId = :staffId')
            ->andWhere('r.workDate < :beforeDate')
            ->andWhere('r.status IN (:openStatuses)')
            ->setParameter('facilityId', $facilityId->toString())
            ->setParameter('staffId', $staffId->toString())
            ->setParameter('beforeDate', $beforeDate->setTime(0, 0, 0), Types::DATE_IMMUTABLE)
            ->setParameter('openStatuses', [
                PunchSessionStatus::Working,
                PunchSessionStatus::OnBreak,
            ])
            ->orderBy('r.workDate', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        return $records;
    }

    public function findOpenBeforeDateByFacility(
        FacilityId $facilityId,
        \DateTimeImmutable $beforeDate,
    ): array {
        /** @var list<TimeRecordEntity> $records */
        $records = $this->em()->createQueryBuilder()
            ->select('r')
            ->from(TimeRecordEntity::class, 'r')
            ->where('r.facilityId = :facilityId')
            ->andWhere('r.workDate < :beforeDate')
            ->andWhere('r.status IN (:openStatuses)')
            ->setParameter('facilityId', $facilityId->toString())
            ->setParameter('beforeDate', $beforeDate->setTime(0, 0, 0), Types::DATE_IMMUTABLE)
            ->setParameter('openStatuses', [
                PunchSessionStatus::Working,
                PunchSessionStatus::OnBreak,
            ])
            ->orderBy('r.workDate', \SortDirection::Ascending)
            ->addOrderBy('r.staffId', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        return $records;
    }

    public function save(TimeRecordEntity $record): void
    {
        $em = $this->em();
        try {
            $em->persist($record);
            $em->flush();
        } catch (UniqueConstraintViolationException $exception) {
            if ($this->managerRegistry !== null) {
                $this->managerRegistry->resetManager();
            } elseif ($em->isOpen()) {
                $em->detach($record);
            }

            throw new DuplicateTimeRecordException('Zeiteintrag fuer diesen Tag wurde zeitgleich bereits angelegt.', previous: $exception);
        }
    }
}
