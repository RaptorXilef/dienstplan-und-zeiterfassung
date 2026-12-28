<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Persistence;

use App\Identity\Application\Port\SecurityAuditLogRepositoryInterface;
use App\Identity\Infrastructure\Persistence\Entity\SecurityAuditLogEntity;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;

final readonly class DoctrineSecurityAuditLogRepository implements SecurityAuditLogRepositoryInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function save(SecurityAuditLogEntity $entry): void
    {
        $this->entityManager->persist($entry);
        $this->entityManager->flush();
    }

    public function findLatest(
        int $limit = 200,
        ?string $actionFilter = null,
        ?array $actionFilters = null,
        ?string $search = null,
        ?\DateTimeImmutable $from = null,
        ?\DateTimeImmutable $to = null,
        int $offset = 0,
    ): array {
        $qb = $this->entityManager
            ->createQueryBuilder()
            ->select('a')
            ->from(SecurityAuditLogEntity::class, 'a')
            ->orderBy('a.occurredAt', \SortDirection::Descending)
            ->addOrderBy('a.id', \SortDirection::Descending)
            ->setFirstResult(max(0, $offset))
            ->setMaxResults(max(1, min(500, $limit)));

        $this->applyFilters($qb, $actionFilter, $actionFilters, $search, $from, $to);

        /** @var list<SecurityAuditLogEntity> $entries */
        $entries = $qb->getQuery()->getResult();

        return $entries;
    }

    public function countFiltered(
        ?string $actionFilter = null,
        ?array $actionFilters = null,
        ?string $search = null,
        ?\DateTimeImmutable $from = null,
        ?\DateTimeImmutable $to = null,
    ): int {
        $qb = $this->entityManager
            ->createQueryBuilder()
            ->select('COUNT(a.id)')
            ->from(SecurityAuditLogEntity::class, 'a');

        $this->applyFilters($qb, $actionFilter, $actionFilters, $search, $from, $to);

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /**
     * @param list<string>|null $actionFilters
     */
    private function applyFilters(
        QueryBuilder $qb,
        ?string $actionFilter,
        ?array $actionFilters,
        ?string $search,
        ?\DateTimeImmutable $from,
        ?\DateTimeImmutable $to,
    ): void {
        if ($actionFilter !== null && trim($actionFilter) !== '') {
            $qb->andWhere('a.action = :action')
                ->setParameter('action', trim($actionFilter));
        } elseif ($actionFilters !== null && $actionFilters !== []) {
            $qb->andWhere('a.action IN (:actions)')
                ->setParameter('actions', $actionFilters);
        }

        if ($search !== null && trim($search) !== '') {
            $normalized = mb_strtolower(trim($search));
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $normalized);
            $qb->andWhere("(LOWER(COALESCE(a.actorEmail, '')) LIKE :search OR LOWER(COALESCE(a.targetId, '')) LIKE :search OR LOWER(a.action) LIKE :search OR LOWER(a.targetType) LIKE :search)")
                ->setParameter('search', '%'.$escaped.'%');
        }

        if ($from !== null) {
            $qb->andWhere('a.occurredAt >= :from')
                ->setParameter('from', $from);
        }

        if ($to !== null) {
            $qb->andWhere('a.occurredAt <= :to')
                ->setParameter('to', $to);
        }
    }
}
