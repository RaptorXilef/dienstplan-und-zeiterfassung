<?php

declare(strict_types=1);

namespace App\WorkspaceStorage\Infrastructure\Persistence;

use App\Contracts\Workspace\StaffSecondmentRecord;
use App\Contracts\Workspace\StaffSecondmentRepositoryInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\UserId;
use App\WorkspaceStorage\Infrastructure\Persistence\Entity\StaffSecondmentEntity;
use Doctrine\ORM\EntityManagerInterface;

final readonly class DoctrineStaffSecondmentRepository implements StaffSecondmentRepositoryInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function save(StaffSecondmentRecord $record): void
    {
        $existing = $this->entityManager->find(StaffSecondmentEntity::class, $record->id);
        if ($existing !== null) {
            $existing->applyFromRecord($record);
        } else {
            $this->entityManager->persist(new StaffSecondmentEntity($record));
        }

        $this->entityManager->flush();
    }

    public function findById(string $id): ?StaffSecondmentRecord
    {
        $entity = $this->entityManager->find(StaffSecondmentEntity::class, $id);

        return $entity?->toRecord();
    }

    public function hasOverlappingActiveSecondment(
        StaffId $staffId,
        string $startIso,
        string $endIso,
        ?string $excludeId = null,
    ): bool {
        $utc = new \DateTimeZone('UTC');
        $startDate = new \DateTimeImmutable($startIso.' 00:00:00', $utc);
        $endDate = new \DateTimeImmutable($endIso.' 00:00:00', $utc);

        $qb = $this->entityManager->createQueryBuilder()
            ->select('COUNT(s.id)')
            ->from(StaffSecondmentEntity::class, 's')
            ->where('s.staffId = :staffId')
            ->andWhere('s.cancelledAt IS NULL')
            ->andWhere('s.startDate <= :endDate')
            ->andWhere('s.endDate >= :startDate')
            ->setParameter('staffId', $staffId->toString())
            ->setParameter('startDate', $startDate)
            ->setParameter('endDate', $endDate);

        if ($excludeId !== null && trim($excludeId) !== '') {
            $qb->andWhere('s.id != :excludeId')
                ->setParameter('excludeId', trim($excludeId));
        }

        return (int) $qb->getQuery()->getSingleScalarResult() > 0;
    }

    public function findActiveForSourceFacilityInRange(
        FacilityId $sourceFacilityId,
        string $fromIso,
        string $toIso,
    ): array {
        $utc = new \DateTimeZone('UTC');

        /** @var list<StaffSecondmentEntity> $entities */
        $entities = $this->entityManager->createQueryBuilder()
            ->select('s')
            ->from(StaffSecondmentEntity::class, 's')
            ->where('s.sourceFacilityId = :facilityId')
            ->andWhere('s.cancelledAt IS NULL')
            ->andWhere('s.startDate <= :toDate')
            ->andWhere('s.endDate >= :fromDate')
            ->setParameter('facilityId', $sourceFacilityId->toString())
            ->setParameter('fromDate', new \DateTimeImmutable($fromIso.' 00:00:00', $utc))
            ->setParameter('toDate', new \DateTimeImmutable($toIso.' 00:00:00', $utc))
            ->orderBy('s.startDate', 'ASC')
            ->addOrderBy('s.createdAt', 'ASC')
            ->getQuery()
            ->getResult();

        return array_map(
            static fn (StaffSecondmentEntity $entity): StaffSecondmentRecord => $entity->toRecord(),
            $entities,
        );
    }

    public function findActiveForTargetFacilityInRange(
        FacilityId $targetFacilityId,
        string $fromIso,
        string $toIso,
    ): array {
        $utc = new \DateTimeZone('UTC');

        /** @var list<StaffSecondmentEntity> $entities */
        $entities = $this->entityManager->createQueryBuilder()
            ->select('s')
            ->from(StaffSecondmentEntity::class, 's')
            ->where('s.targetFacilityId = :facilityId')
            ->andWhere('s.cancelledAt IS NULL')
            ->andWhere('s.startDate <= :toDate')
            ->andWhere('s.endDate >= :fromDate')
            ->setParameter('facilityId', $targetFacilityId->toString())
            ->setParameter('fromDate', new \DateTimeImmutable($fromIso.' 00:00:00', $utc))
            ->setParameter('toDate', new \DateTimeImmutable($toIso.' 00:00:00', $utc))
            ->orderBy('s.startDate', 'ASC')
            ->addOrderBy('s.createdAt', 'ASC')
            ->getQuery()
            ->getResult();

        return array_map(
            static fn (StaffSecondmentEntity $entity): StaffSecondmentRecord => $entity->toRecord(),
            $entities,
        );
    }

    public function findActiveForStaffOnDate(StaffId $staffId, string $dateIso): ?StaffSecondmentRecord
    {
        $utc = new \DateTimeZone('UTC');
        $date = new \DateTimeImmutable($dateIso.' 00:00:00', $utc);

        /** @var ?StaffSecondmentEntity $entity */
        $entity = $this->entityManager->createQueryBuilder()
            ->select('s')
            ->from(StaffSecondmentEntity::class, 's')
            ->where('s.staffId = :staffId')
            ->andWhere('s.cancelledAt IS NULL')
            ->andWhere('s.startDate <= :date')
            ->andWhere('s.endDate >= :date')
            ->setParameter('staffId', $staffId->toString())
            ->setParameter('date', $date)
            ->orderBy('s.startDate', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $entity?->toRecord();
    }

    public function findActiveForStaffInRange(StaffId $staffId, string $fromIso, string $toIso): array
    {
        $utc = new \DateTimeZone('UTC');

        /** @var list<StaffSecondmentEntity> $entities */
        $entities = $this->entityManager->createQueryBuilder()
            ->select('s')
            ->from(StaffSecondmentEntity::class, 's')
            ->where('s.staffId = :staffId')
            ->andWhere('s.cancelledAt IS NULL')
            ->andWhere('s.startDate <= :toDate')
            ->andWhere('s.endDate >= :fromDate')
            ->setParameter('staffId', $staffId->toString())
            ->setParameter('fromDate', new \DateTimeImmutable($fromIso.' 00:00:00', $utc))
            ->setParameter('toDate', new \DateTimeImmutable($toIso.' 00:00:00', $utc))
            ->orderBy('s.startDate', 'ASC')
            ->getQuery()
            ->getResult();

        return array_map(
            static fn (StaffSecondmentEntity $entity): StaffSecondmentRecord => $entity->toRecord(),
            $entities,
        );
    }

    public function listForFacility(FacilityId $facilityId): array
    {
        /** @var list<StaffSecondmentEntity> $entities */
        $entities = $this->entityManager->createQueryBuilder()
            ->select('s')
            ->from(StaffSecondmentEntity::class, 's')
            ->where('s.sourceFacilityId = :facilityId OR s.targetFacilityId = :facilityId')
            ->setParameter('facilityId', $facilityId->toString())
            ->orderBy('s.startDate', 'DESC')
            ->addOrderBy('s.createdAt', 'DESC')
            ->getQuery()
            ->getResult();

        return array_map(
            static fn (StaffSecondmentEntity $entity): StaffSecondmentRecord => $entity->toRecord(),
            $entities,
        );
    }

    public function cancel(string $id, UserId $cancelledByUserId, \DateTimeImmutable $cancelledAt): void
    {
        $entity = $this->entityManager->find(StaffSecondmentEntity::class, $id);
        if ($entity === null) {
            return;
        }

        $entity->cancel($cancelledByUserId->toString(), $cancelledAt);
        $this->entityManager->flush();
    }

    public function shortenEndDate(string $id, string $newEndDateIso): void
    {
        $entity = $this->entityManager->find(StaffSecondmentEntity::class, $id);
        if ($entity === null) {
            return;
        }

        $entity->shortenEndDate($newEndDateIso);
        $this->entityManager->flush();
    }
}
