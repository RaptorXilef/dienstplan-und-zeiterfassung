<?php

declare(strict_types=1);

namespace App\Identity\Application\ToggleUserActive;

use App\SharedKernel\Domain\UserId;

final readonly class ToggleUserActiveCommand
{
    public function __construct(
        public UserId $targetUserId,
        public UserId $actingUserId,
        public bool $active,
    ) {
    }
}
