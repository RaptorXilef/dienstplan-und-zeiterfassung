<?php

declare(strict_types=1);

namespace App\Identity\Application\ToggleUserActive;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\SharedKernel\Domain\UserId;

final readonly class ToggleUserActiveCommand
{
    public function __construct(
        public UserId $targetUserId,
        public AuthenticatedActorInterface $actor,
        public bool $active,
        public ?string $reason = null,
        public ?int $retentionYears = null,
        public ?\DateTimeImmutable $scheduledDeletionAt = null,
        public bool $clearAccessEndDate = false,
        public ?\DateTimeImmutable $newAccessEndDate = null,
    ) {
    }
}
