<?php

declare(strict_types=1);

namespace App\Notifications\Application;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\Notifications\Application\Port\NotificationRepositoryInterface;
use App\Notifications\Infrastructure\Persistence\Entity\NotificationEntity;
use App\SharedKernel\Domain\ClockInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final readonly class NotificationCenterService
{
    public function __construct(
        private NotificationRepositoryInterface $notificationRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return list<NotificationEntity>
     */
    public function listForActor(AuthenticatedActorInterface $actor, bool $onlyUnread = false, int $limit = 100): array
    {
        return $this->notificationRepository->findForUser(
            recipientUserId: $actor->getActorUserId(),
            onlyUnread: $onlyUnread,
            limit: $limit,
        );
    }

    public function countUnreadForActor(AuthenticatedActorInterface $actor): int
    {
        return $this->notificationRepository->countUnreadForUser($actor->getActorUserId());
    }

    public function countReadForActor(AuthenticatedActorInterface $actor): int
    {
        return $this->notificationRepository->countReadForUser($actor->getActorUserId());
    }

    public function markReadForActor(AuthenticatedActorInterface $actor, string $notificationId): void
    {
        $notification = $this->notificationRepository->findById($notificationId);
        if ($notification === null) {
            throw new AccessDeniedException('Benachrichtigung nicht gefunden oder kein Zugriff.');
        }

        if (!$notification->getRecipientUserId()->equals($actor->getActorUserId())) {
            throw new AccessDeniedException('Kein Zugriff auf diese Benachrichtigung.');
        }

        $notification->markRead($this->clock->now());
        $this->notificationRepository->save($notification);
    }

    public function markAllReadForActor(AuthenticatedActorInterface $actor): int
    {
        return $this->notificationRepository->markAllReadForUser(
            recipientUserId: $actor->getActorUserId(),
            now: $this->clock->now(),
        );
    }

    public function deleteOneForActor(AuthenticatedActorInterface $actor, string $notificationId): void
    {
        $notification = $this->notificationRepository->findById($notificationId);
        if ($notification === null) {
            throw new AccessDeniedException('Benachrichtigung nicht gefunden oder kein Zugriff.');
        }

        if (!$notification->getRecipientUserId()->equals($actor->getActorUserId())) {
            throw new AccessDeniedException('Kein Zugriff auf diese Benachrichtigung.');
        }

        $this->notificationRepository->deleteOneForUser($notificationId, $actor->getActorUserId());
    }

    /**
     * @param list<string> $notificationIds
     */
    public function deleteManyForActor(AuthenticatedActorInterface $actor, array $notificationIds): int
    {
        $cleanIds = [];
        foreach ($notificationIds as $id) {
            $trimmed = trim($id);
            if ($trimmed !== '') {
                $cleanIds[$trimmed] = $trimmed;
            }
        }

        if ($cleanIds === []) {
            return 0;
        }

        return $this->notificationRepository->deleteManyForUser(
            ids: array_values($cleanIds),
            recipientUserId: $actor->getActorUserId(),
        );
    }

    public function deleteAllReadForActor(AuthenticatedActorInterface $actor): int
    {
        return $this->notificationRepository->deleteAllReadForUser($actor->getActorUserId());
    }
}
