<?php

declare(strict_types=1);

namespace App\Notifications\Infrastructure\Persistence;

use App\Contracts\Notifications\UnreadNotificationCounterInterface;
use App\Notifications\Application\Port\NotificationRepositoryInterface;
use App\SharedKernel\Domain\UserId;

final readonly class DoctrineUnreadNotificationCounter implements UnreadNotificationCounterInterface
{
    public function __construct(
        private NotificationRepositoryInterface $notificationRepository,
    ) {
    }

    public function countUnreadForUser(UserId $userId): int
    {
        return $this->notificationRepository->countUnreadForUser($userId);
    }
}
