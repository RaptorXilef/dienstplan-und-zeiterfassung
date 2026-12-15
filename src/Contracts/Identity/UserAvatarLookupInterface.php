<?php

declare(strict_types=1);

namespace App\Contracts\Identity;

use App\SharedKernel\Domain\UserId;

interface UserAvatarLookupInterface
{
    public function hasAvatar(UserId $userId): bool;
}
