<?php

declare(strict_types=1);

namespace App\TimeTracking\Infrastructure\Persistence;

use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\TimeTracking\Application\Port\TimeRecordRepositoryInterface;
use App\TimeTracking\Domain\PunchSessionStatus;
use App\TimeTracking\Domain\TimeEntryConfirmationStatus;
use App\TimeTracking\Infrastructure\Persistence\Entity\TimeRecordEntity;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;

final readonly class DoctrineTimeRecordRepository implements TimeRecordRepositoryInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function findById(string $id): ?TimeRecordEntity
    {
        return $this->entityManager->find(TimeRecordEntity::class, $id);
    }

    public function findByFacilityStaffAndDate(
        FacilityId $facilityId,
        StaffId $staffId,
        \DateTimeImmutable $workDate,
    ): ?TimeRecordEntity {
        $normalizedDate = $workDate->setTime(0, 0, 0);

        /** @var TimeRecordEntity|null $record */
        $record = $this->entityManager->createQueryBuilder()
            ->select('r')
            ->from(TimeRecordEntity::class, 'r')
            ->where('r.facilityId = :facilityId')
            ->andWhere('r.staffId = :staffId')
            ->andWhere('r.workDate = :workDate')
            ->setParameter('facilityId', $facilityId->toString())
            ->setParameter('staffId', $staffId->toString())
            ->setParameter('workDate', $normalizedDate, Types::DATE_IMMUTABLE)
            ->getQuery()
            ->getOneOrNullResult();

        return $record;
    }

    public function findByFacilityAndStaffInRange(
        FacilityId $facilityId,
        StaffId $staffId,
        \DateTimeImmutable $fromDate,
        \DateTimeImmutable $toDate,
    ): array {
        /** @var list<TimeRecordEntity> $records */
        $records = $this->entityManager->createQueryBuilder()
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
        $records = $this->entityManager->createQueryBuilder()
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
        $records = $this->entityManager->createQueryBuilder()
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
        $records = $this->entityManager->createQueryBuilder()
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

    public function findCheckedOutByFacilityForYear(
        FacilityId $facilityId,
        int $year,
    ): array {
        // Include (year - 1)-12-31 so New Year's Eve overnight shifts (e.g. 31.12. 20:00 -> 01.01. 04:30)
        // accurately contribute their 00:00-04:30 spillover slice to YYYY-01-01.
        $fromDate = new \DateTimeImmutable(sprintf('%04d-12-31 00:00:00', $year - 1));
        $toDate = new \DateTimeImmutable(sprintf('%04d-12-31 00:00:00', $year));

        /** @var list<TimeRecordEntity> $records */
        $records = $this->entityManager->createQueryBuilder()
            ->select('r')
            ->from(TimeRecordEntity::class, 'r')
            ->where('r.facilityId = :facilityId')
            ->andWhere('r.status = :status')
            ->andWhere('r.workDate >= :fromDate')
            ->andWhere('r.workDate <= :toDate')
            ->setParameter('facilityId', $facilityId->toString())
            ->setParameter('status', PunchSessionStatus::CheckedOut)
            ->setParameter('fromDate', $fromDate, Types::DATE_IMMUTABLE)
            ->setParameter('toDate', $toDate, Types::DATE_IMMUTABLE)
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
        $records = $this->entityManager->createQueryBuilder()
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
        $records = $this->entityManager->createQueryBuilder()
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
        $this->entityManager->persist($record);
        $this->entityManager->flush();
    }
}
