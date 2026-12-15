<?php

declare(strict_types=1);

namespace App\Notifications\Infrastructure\Persistence;

use App\Contracts\Notifications\NotificationDispatcherInterface;
use App\Contracts\Notifications\NotificationDispatchItem;
use App\Notifications\Application\Port\NotificationRepositoryInterface;
use App\Notifications\Infrastructure\Persistence\Entity\NotificationEntity;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\IdGeneratorInterface;

final readonly class DoctrineNotificationDispatcher implements NotificationDispatcherInterface
{
    public function __construct(
        private NotificationRepositoryInterface $notificationRepository,
        private IdGeneratorInterface $idGenerator,
        private ClockInterface $clock,
    ) {
    }

    public function dispatch(NotificationDispatchItem ...$items): void
    {
        if ($items === []) {
            return;
        }

        $now = $this->clock->now();
        $entities = [];
        foreach ($items as $item) {
            $entities[] = new NotificationEntity(
                id: $this->idGenerator->generateUuidV7(),
                recipientUserId: $item->recipientUserId,
                facilityId: $item->facilityId,
                type: $item->type,
                title: $item->title,
                body: $item->body,
                actionUrl: $item->actionUrl,
                createdAt: $now,
            );
        }

        $this->notificationRepository->saveAll($entities);
    }
}
