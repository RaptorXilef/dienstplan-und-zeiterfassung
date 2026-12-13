<?php

declare(strict_types=1);

namespace App\Identity\Application\ManagePermissionGroups;

use App\Contracts\Security\AuthenticatedActorInterface;

final readonly class DeletePermissionGroupCommand
{
    public function __construct(
        public AuthenticatedActorInterface $actor,
        public string $groupId,
    ) {
    }
}
