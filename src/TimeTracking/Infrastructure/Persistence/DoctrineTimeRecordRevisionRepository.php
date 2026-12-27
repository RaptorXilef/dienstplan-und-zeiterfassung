<?php

declare(strict_types=1);

namespace App\TimeTracking\Infrastructure\Persistence;

use App\TimeTracking\Application\Port\TimeRecordRevisionRepositoryInterface;
use App\TimeTracking\Infrastructure\Persistence\Entity\TimeRecordRevisionEntity;
use Doctrine\ORM\EntityManagerInterface;

final readonly class DoctrineTimeRecordRevisionRepository implements TimeRecordRevisionRepositoryInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function findByTimeRecordIds(array $timeRecordIds): array
    {
        if ($timeRecordIds === []) {
            return [];
        }

        /** @var list<TimeRecordRevisionEntity> $revisions */
        $revisions = $this->entityManager->createQueryBuilder()
            ->select('rev')
            ->from(TimeRecordRevisionEntity::class, 'rev')
            ->where('rev.timeRecordId IN (:recordIds)')
            ->setParameter('recordIds', $timeRecordIds)
            ->orderBy('rev.editedAt', \SortDirection::Descending)
            ->addOrderBy('rev.id', \SortDirection::Descending)
            ->getQuery()
            ->getResult();

        /** @var array<string, list<TimeRecordRevisionEntity>> $grouped */
        $grouped = [];
        foreach ($revisions as $revision) {
            $grouped[$revision->getTimeRecordId()][] = $revision;
        }

        return $grouped;
    }

    public function findLatestForRecord(string $timeRecordId): ?TimeRecordRevisionEntity
    {
        /** @var TimeRecordRevisionEntity|null $revision */
        $revision = $this->entityManager->createQueryBuilder()
            ->select('rev')
            ->from(TimeRecordRevisionEntity::class, 'rev')
            ->where('rev.timeRecordId = :recordId')
            ->setParameter('recordId', $timeRecordId)
            ->orderBy('rev.editedAt', \SortDirection::Descending)
            ->addOrderBy('rev.id', \SortDirection::Descending)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $revision;
    }

    public function save(TimeRecordRevisionEntity $revision): void
    {
        $this->entityManager->persist($revision);
        $this->entityManager->flush();
    }
}
