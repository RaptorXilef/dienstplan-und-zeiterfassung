<?php

declare(strict_types=1);

namespace App\Support\Infrastructure\Persistence;

use App\Support\Application\Port\SupportTagRepositoryInterface;
use App\Support\Infrastructure\Persistence\Entity\SupportTagEntity;
use App\Support\Infrastructure\Persistence\Entity\SupportTicketTagEntity;
use Doctrine\ORM\EntityManagerInterface;

final readonly class DoctrineSupportTagRepository implements SupportTagRepositoryInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function save(SupportTagEntity $tag): void
    {
        $this->entityManager->persist($tag);
        $this->entityManager->flush();
    }

    public function delete(SupportTagEntity $tag): void
    {
        $this->entityManager->remove($tag);
        $this->entityManager->flush();
    }

    public function findById(string $id): ?SupportTagEntity
    {
        return $this->entityManager->find(SupportTagEntity::class, $id);
    }

    public function findBySlug(string $slug): ?SupportTagEntity
    {
        /** @var SupportTagEntity|null $tag */
        $tag = $this->entityManager
            ->createQueryBuilder()
            ->select('t')
            ->from(SupportTagEntity::class, 't')
            ->where('t.slug = :slug')
            ->setParameter('slug', $slug)
            ->getQuery()
            ->getOneOrNullResult();

        return $tag;
    }

    public function findAllOrdered(): array
    {
        /** @var list<SupportTagEntity> $tags */
        $tags = $this->entityManager
            ->createQueryBuilder()
            ->select('t')
            ->from(SupportTagEntity::class, 't')
            ->orderBy('t.name', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        return $tags;
    }

    public function findByIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        /** @var list<SupportTagEntity> $tags */
        $tags = $this->entityManager
            ->createQueryBuilder()
            ->select('t')
            ->from(SupportTagEntity::class, 't')
            ->where('t.id IN (:ids)')
            ->setParameter('ids', array_values(array_unique($ids)))
            ->orderBy('t.name', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        return $tags;
    }

    public function countTicketsPerTag(): array
    {
        /** @var list<array{tagId: string, ticketCount: int|string}> $rows */
        $rows = $this->entityManager
            ->createQueryBuilder()
            ->select('tt.tagId AS tagId, COUNT(tt.ticketId) AS ticketCount')
            ->from(SupportTicketTagEntity::class, 'tt')
            ->groupBy('tt.tagId')
            ->getQuery()
            ->getArrayResult();

        $counts = [];
        foreach ($rows as $row) {
            $counts[$row['tagId']] = (int) $row['ticketCount'];
        }

        return $counts;
    }
}
