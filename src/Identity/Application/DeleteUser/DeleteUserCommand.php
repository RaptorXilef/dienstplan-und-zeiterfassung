<?php

declare(strict_types=1);

namespace App\Identity\Application\DeleteUser;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\SharedKernel\Domain\UserId;

final readonly class DeleteUserCommand
{
    public function __construct(
        public UserId $targetUserId,
        public AuthenticatedActorInterface $actor,
    ) {
    }
}
