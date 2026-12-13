<?php

declare(strict_types=1);

namespace App\Identity\Application\Mfa;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\SharedKernel\Domain\UserId;

final readonly class ResetUserMfaCommand
{
    public function __construct(
        public UserId $targetUserId,
        public AuthenticatedActorInterface $actor,
    ) {
    }
}
