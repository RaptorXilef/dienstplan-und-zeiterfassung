<?php

declare(strict_types=1);

namespace App\Contracts\Identity;

use App\Contracts\Security\UserRole;
use App\SharedKernel\Domain\UserId;

final readonly class AdminAccountSummary
{
    public function __construct(
        public UserId $userId,
        public string $displayName,
        public UserRole $role,
        public bool $isFictionalEmail,
    ) {
    }
}
