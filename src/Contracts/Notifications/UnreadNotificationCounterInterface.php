<?php

declare(strict_types=1);

namespace App\Contracts\Notifications;

use App\SharedKernel\Domain\UserId;

interface UnreadNotificationCounterInterface
{
    public function countUnreadForUser(UserId $userId): int;
}
