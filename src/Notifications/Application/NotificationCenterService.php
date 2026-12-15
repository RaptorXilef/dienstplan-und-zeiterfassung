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
}
