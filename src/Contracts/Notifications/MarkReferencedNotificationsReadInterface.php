<?php

declare(strict_types=1);

namespace App\Contracts\Notifications;

interface MarkReferencedNotificationsReadInterface
{
    /**
     * Marks all unread in-app notifications matching the given reference as read across all users.
     */
    public function markUnreadReadByReference(string $referenceType, string $referenceId): int;
}
