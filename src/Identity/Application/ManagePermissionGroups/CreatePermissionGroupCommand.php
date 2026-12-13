<?php

declare(strict_types=1);

namespace App\Identity\Application\ManagePermissionGroups;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\Permission;
use App\Contracts\Security\UserRole;

final readonly class CreatePermissionGroupCommand
{
    /**
     * @param list<Permission> $permissions
     */
    public function __construct(
        public AuthenticatedActorInterface $actor,
        public string $code,
        public string $name,
        public ?string $description,
        public UserRole $targetRole,
        public array $permissions,
        public bool $isSystemDefault = false,
    ) {
    }
}
