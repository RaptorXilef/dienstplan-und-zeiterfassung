<?php

declare(strict_types=1);

namespace App\WorkspaceStorage\Infrastructure\Persistence;

use App\Contracts\Workspace\StaffTransferRecord;
use App\Contracts\Workspace\StaffTransferRepositoryInterface;
use App\SharedKernel\Domain\StaffId;
use App\WorkspaceStorage\Infrastructure\Persistence\Entity\StaffTransferEntity;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManagerInterface;

final readonly class DoctrineStaffTransferRepository implements StaffTransferRepositoryInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function recordTransfer(StaffTransferRecord $record): void
    {
        $this->entityManager->persist(new StaffTransferEntity($record));
        $this->entityManager->flush();
    }

    public function findByStaffId(StaffId $staffId): ?StaffTransferRecord
    {
        /** @var ?StaffTransferEntity $entity */
        $entity = $this->entityManager->createQueryBuilder()
            ->select('t')
            ->from(StaffTransferEntity::class, 't')
            ->where('t.sourceStaffId = :staffId OR t.targetStaffId = :staffId')
            ->setParameter('staffId', $staffId->toString())
            ->orderBy('t.effectiveDate', \SortDirection::Descending)
            ->addOrderBy('t.createdAt', \SortDirection::Descending)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $entity?->toRecord();
    }

    public function findByIdForUpdate(string $transferId): ?StaffTransferRecord
    {
        $lockMode = $this->entityManager->getConnection()->getDatabasePlatform() instanceof SQLitePlatform
            ? LockMode::NONE
            : LockMode::PESSIMISTIC_WRITE;

        $entity = $this->entityManager->find(StaffTransferEntity::class, $transferId, $lockMode);

        return $entity?->toRecord();
    }

    public function findPendingUserRelinks(\DateTimeImmutable $asOfDate): array
    {
        $utcDate = new \DateTimeImmutable($asOfDate->format('Y-m-d').' 00:00:00', new \DateTimeZone('UTC'));

        /** @var list<StaffTransferEntity> $entities */
        $entities = $this->entityManager->createQueryBuilder()
            ->select('t')
            ->from(StaffTransferEntity::class, 't')
            ->where('t.linkedUserId IS NOT NULL')
            ->andWhere('t.userRelinkedAt IS NULL')
            ->andWhere('t.effectiveDate <= :asOfDate')
            ->setParameter('asOfDate', $utcDate)
            ->orderBy('t.effectiveDate', \SortDirection::Ascending)
            ->addOrderBy('t.createdAt', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        return array_map(
            static fn (StaffTransferEntity $entity): StaffTransferRecord => $entity->toRecord(),
            $entities,
        );
    }

    public function markUserRelinked(string $transferId, \DateTimeImmutable $relinkedAt): void
    {
        $entity = $this->entityManager->find(StaffTransferEntity::class, $transferId);
        if ($entity === null) {
            return;
        }

        $entity->markUserRelinked($relinkedAt);
        $this->entityManager->flush();
    }
}
