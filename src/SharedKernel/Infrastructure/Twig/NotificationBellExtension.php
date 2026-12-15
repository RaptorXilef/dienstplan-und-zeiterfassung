<?php

declare(strict_types=1);

namespace App\SharedKernel\Infrastructure\Twig;

use App\Contracts\Notifications\UnreadNotificationCounterInterface;
use App\Contracts\Security\CurrentActorProviderInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

final class NotificationBellExtension extends AbstractExtension
{
    public function __construct(
        private readonly CurrentActorProviderInterface $actorProvider,
        private readonly UnreadNotificationCounterInterface $unreadCounter,
    ) {
    }

    /**
     * @return list<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('unread_notification_count', $this->getUnreadCount(...)),
        ];
    }

    public function getUnreadCount(): int
    {
        $actor = $this->actorProvider->getCurrentActor();
        if ($actor === null || !$actor->isActive()) {
            return 0;
        }

        try {
            return $this->unreadCounter->countUnreadForUser($actor->getActorUserId());
        } catch (\Throwable) {
            return 0;
        }
    }
}
