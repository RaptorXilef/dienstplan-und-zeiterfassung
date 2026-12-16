<?php

declare(strict_types=1);

namespace App\Contracts\Notifications;

use App\SharedKernel\Domain\UserId;

interface MailRecipientLookupInterface
{
    public function findByUserId(UserId $userId): ?MailRecipientProfile;
}
