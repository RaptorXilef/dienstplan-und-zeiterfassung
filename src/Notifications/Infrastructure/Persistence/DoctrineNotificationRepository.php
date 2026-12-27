<?php

declare(strict_types=1);

namespace App\Notifications\Infrastructure\Persistence;

use App\Notifications\Application\Port\NotificationRepositoryInterface;
use App\Notifications\Infrastructure\Persistence\Entity\NotificationEntity;
use App\SharedKernel\Domain\UserId;
use Doctrine\ORM\EntityManagerInterface;

final readonly class DoctrineNotificationRepository implements NotificationRepositoryInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function saveAll(array $entities): void
    {
        if ($entities === []) {
            return;
        }

        foreach ($entities as $entity) {
            $this->entityManager->persist($entity);
        }

        $this->entityManager->flush();
    }

    public function save(NotificationEntity $entity): void
    {
        $this->entityManager->persist($entity);
        $this->entityManager->flush();
    }

    public function findById(string $id): ?NotificationEntity
    {
        return $this->entityManager->find(NotificationEntity::class, $id);
    }

    public function findForUser(UserId $recipientUserId, bool $onlyUnread = false, int $limit = 100): array
    {
        $qb = $this->entityManager
            ->createQueryBuilder()
            ->select('n')
            ->from(NotificationEntity::class, 'n')
            ->where('n.recipientUserId = :recipientUserId')
            ->setParameter('recipientUserId', $recipientUserId->toString())
            ->orderBy('n.createdAt', \SortDirection::Descending)
            ->setMaxResults(max(1, min(200, $limit)));

        if ($onlyUnread) {
            $qb->andWhere('n.isRead = false');
        }

        /** @var list<NotificationEntity> $results */
        $results = $qb->getQuery()->getResult();

        return $results;
    }

    public function countUnreadForUser(UserId $recipientUserId): int
    {
        $count = $this->entityManager
            ->createQueryBuilder()
            ->select('COUNT(n.id)')
            ->from(NotificationEntity::class, 'n')
            ->where('n.recipientUserId = :recipientUserId')
            ->andWhere('n.isRead = false')
            ->setParameter('recipientUserId', $recipientUserId->toString())
            ->getQuery()
            ->getSingleScalarResult();

        return (int) $count;
    }

    public function countReadForUser(UserId $recipientUserId): int
    {
        $count = $this->entityManager
            ->createQueryBuilder()
            ->select('COUNT(n.id)')
            ->from(NotificationEntity::class, 'n')
            ->where('n.recipientUserId = :recipientUserId')
            ->andWhere('n.isRead = true')
            ->setParameter('recipientUserId', $recipientUserId->toString())
            ->getQuery()
            ->getSingleScalarResult();

        return (int) $count;
    }

    public function markAllReadForUser(UserId $recipientUserId, \DateTimeImmutable $now): int
    {
        $affected = $this->entityManager
            ->createQueryBuilder()
            ->update(NotificationEntity::class, 'n')
            ->set('n.isRead', ':isRead')
            ->set('n.readAt', ':readAt')
            ->where('n.recipientUserId = :recipientUserId')
            ->andWhere('n.isRead = false')
            ->setParameter('isRead', true)
            ->setParameter('readAt', $now)
            ->setParameter('recipientUserId', $recipientUserId->toString())
            ->getQuery()
            ->execute();

        return is_int($affected) ? $affected : 0;
    }

    public function markUnreadReadByReference(string $referenceType, string $referenceId, \DateTimeImmutable $now): int
    {
        $affected = $this->entityManager
            ->createQueryBuilder()
            ->update(NotificationEntity::class, 'n')
            ->set('n.isRead', ':isRead')
            ->set('n.readAt', ':readAt')
            ->where('n.referenceType = :referenceType')
            ->andWhere('n.referenceId = :referenceId')
            ->andWhere('n.isRead = false')
            ->setParameter('isRead', true)
            ->setParameter('readAt', $now)
            ->setParameter('referenceType', $referenceType)
            ->setParameter('referenceId', $referenceId)
            ->getQuery()
            ->execute();

        return is_int($affected) ? $affected : 0;
    }

    public function deleteOneForUser(string $id, UserId $recipientUserId): bool
    {
        $affected = $this->entityManager
            ->createQueryBuilder()
            ->delete(NotificationEntity::class, 'n')
            ->where('n.id = :id')
            ->andWhere('n.recipientUserId = :recipientUserId')
            ->setParameter('id', $id)
            ->setParameter('recipientUserId', $recipientUserId->toString())
            ->getQuery()
            ->execute();

        return is_int($affected) && $affected > 0;
    }

    public function deleteManyForUser(array $ids, UserId $recipientUserId): int
    {
        if ($ids === []) {
            return 0;
        }

        $affected = $this->entityManager
            ->createQueryBuilder()
            ->delete(NotificationEntity::class, 'n')
            ->where('n.recipientUserId = :recipientUserId')
            ->andWhere('n.id IN (:ids)')
            ->setParameter('recipientUserId', $recipientUserId->toString())
            ->setParameter('ids', $ids)
            ->getQuery()
            ->execute();

        return is_int($affected) ? $affected : 0;
    }

    public function deleteAllReadForUser(UserId $recipientUserId): int
    {
        $affected = $this->entityManager
            ->createQueryBuilder()
            ->delete(NotificationEntity::class, 'n')
            ->where('n.recipientUserId = :recipientUserId')
            ->andWhere('n.readAt IS NOT NULL')
            ->setParameter('recipientUserId', $recipientUserId->toString())
            ->getQuery()
            ->execute();

        return is_int($affected) ? $affected : 0;
    }
}
