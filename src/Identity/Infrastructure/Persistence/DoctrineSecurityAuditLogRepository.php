<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Persistence;

use App\Identity\Application\Port\SecurityAuditLogRepositoryInterface;
use App\Identity\Infrastructure\Persistence\Entity\SecurityAuditLogEntity;
use Doctrine\ORM\EntityManagerInterface;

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

    public function findLatest(int $limit = 200, ?string $actionFilter = null, ?array $actionFilters = null): array
    {
        $qb = $this->entityManager
            ->createQueryBuilder()
            ->select('a')
            ->from(SecurityAuditLogEntity::class, 'a')
            ->orderBy('a.occurredAt', \SortDirection::Descending)
            ->addOrderBy('a.id', \SortDirection::Descending)
            ->setMaxResults(max(1, min(500, $limit)));

        if ($actionFilter !== null && trim($actionFilter) !== '') {
            $qb->where('a.action = :action')
                ->setParameter('action', trim($actionFilter));
        } elseif ($actionFilters !== null && $actionFilters !== []) {
            $qb->where('a.action IN (:actions)')
                ->setParameter('actions', $actionFilters);
        }

        /** @var list<SecurityAuditLogEntity> $entries */
        $entries = $qb->getQuery()->getResult();

        return $entries;
    }
}
