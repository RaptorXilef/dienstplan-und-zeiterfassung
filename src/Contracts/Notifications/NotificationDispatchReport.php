<?php

declare(strict_types=1);

namespace App\Contracts\Notifications;

final readonly class NotificationDispatchReport
{
    public function __construct(
        public int $notificationsCreated,
        public int $emailsDelivered,
    ) {
    }
}
