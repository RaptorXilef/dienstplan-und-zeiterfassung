<?php

declare(strict_types=1);

namespace App\Contracts\Notifications;

interface NotificationDispatcherInterface
{
    public function dispatch(NotificationDispatchItem ...$items): void;
}
