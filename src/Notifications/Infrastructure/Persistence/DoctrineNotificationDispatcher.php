<?php

declare(strict_types=1);

namespace App\Notifications\Infrastructure\Persistence;

use App\Contracts\Notifications\MarkReferencedNotificationsReadInterface;
use App\Contracts\Notifications\NotificationDispatchItem;
use App\Contracts\Notifications\NotificationDispatchReport;
use App\Contracts\Notifications\ReportingNotificationDispatcherInterface;
use App\Notifications\Application\Port\NotificationRepositoryInterface;
use App\Notifications\Infrastructure\Mail\NotificationEmailBridge;
use App\Notifications\Infrastructure\Persistence\Entity\NotificationEntity;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\IdGeneratorInterface;
use Psr\Log\LoggerInterface;

final readonly class DoctrineNotificationDispatcher implements ReportingNotificationDispatcherInterface, MarkReferencedNotificationsReadInterface
{
    public function __construct(
        private NotificationRepositoryInterface $notificationRepository,
        private IdGeneratorInterface $idGenerator,
        private ClockInterface $clock,
        private ?NotificationEmailBridge $emailBridge = null,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function dispatch(NotificationDispatchItem ...$items): void
    {
        $this->dispatchWithReport(...$items);
    }

    public function dispatchWithReport(NotificationDispatchItem ...$items): NotificationDispatchReport
    {
        if ($items === []) {
            return new NotificationDispatchReport(0, 0);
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
                referenceType: $item->referenceType,
                referenceId: $item->referenceId,
            );
        }

        try {
            $this->notificationRepository->saveAll($entities);
        } catch (\Throwable $exception) {
            $this->logger?->warning('Failed to persist in-app notifications after business commit: {message}', [
                'count' => count($entities),
                'message' => $exception->getMessage(),
            ]);

            return new NotificationDispatchReport(0, 0);
        }

        $emailsDelivered = 0;
        if ($this->emailBridge !== null) {
            foreach ($items as $item) {
                try {
                    if ($this->emailBridge->deliverForItem($item)) {
                        ++$emailsDelivered;
                    }
                } catch (\Throwable $exception) {
                    $this->logger?->warning('Failed to queue/deliver notification email for recipient {recipientId}: {message}', [
                        'recipientId' => $item->recipientUserId->toString(),
                        'message' => $exception->getMessage(),
                    ]);
                }
            }
        }

        return new NotificationDispatchReport(
            notificationsCreated: count($entities),
            emailsDelivered: $emailsDelivered,
        );
    }

    public function markUnreadReadByReference(string $referenceType, string $referenceId): int
    {
        return $this->notificationRepository->markUnreadReadByReference(
            referenceType: $referenceType,
            referenceId: $referenceId,
            now: $this->clock->now(),
        );
    }
}
