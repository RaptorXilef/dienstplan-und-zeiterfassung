<?php

declare(strict_types=1);

namespace App\Identity\Application\PromoteUser;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\UserRole;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\UserId;

final readonly class PromoteUserCommand
{
    public const string STAFF_LINK_KEEP = 'keep';
    public const string STAFF_LINK_DETACH = 'detach';

    /**
     * @param list<FacilityId> $regionalFacilityIds
     */
    public function __construct(
        public UserId $targetUserId,
        public AuthenticatedActorInterface $actor,
        public UserRole $targetRole,
        public ?FacilityId $targetFacilityId = null,
        public ?CarrierId $targetCarrierId = null,
        public string $staffLinkMode = self::STAFF_LINK_DETACH,
        public array $regionalFacilityIds = [],
    ) {
    }
}
