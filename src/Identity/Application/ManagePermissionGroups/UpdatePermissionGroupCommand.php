<?php

declare(strict_types=1);

namespace App\Identity\Application\ManagePermissionGroups;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\Permission;

final readonly class UpdatePermissionGroupCommand
{
    /**
     * @param list<Permission> $permissions
     */
    public function __construct(
        public AuthenticatedActorInterface $actor,
        public string $groupId,
        public string $name,
        public ?string $description,
        public array $permissions,
    ) {
    }
}
