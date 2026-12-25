<?php

declare(strict_types=1);

namespace App\Notifications\Application\Port;

use App\Notifications\Infrastructure\Persistence\Entity\NotificationEntity;
use App\SharedKernel\Domain\UserId;

interface NotificationRepositoryInterface
{
    /**
     * @param list<NotificationEntity> $entities
     */
    public function saveAll(array $entities): void;

    public function save(NotificationEntity $entity): void;

    public function findById(string $id): ?NotificationEntity;

    /**
     * @return list<NotificationEntity>
     */
    public function findForUser(UserId $recipientUserId, bool $onlyUnread = false, int $limit = 100): array;

    public function countUnreadForUser(UserId $recipientUserId): int;

    public function countReadForUser(UserId $recipientUserId): int;

    public function markAllReadForUser(UserId $recipientUserId, \DateTimeImmutable $now): int;

    public function markUnreadReadByReference(string $referenceType, string $referenceId, \DateTimeImmutable $now): int;

    public function deleteOneForUser(string $id, UserId $recipientUserId): bool;

    /**
     * @param list<string> $ids
     */
    public function deleteManyForUser(array $ids, UserId $recipientUserId): int;

    public function deleteAllReadForUser(UserId $recipientUserId): int;
}
