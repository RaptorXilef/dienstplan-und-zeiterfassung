<?php

declare(strict_types=1);

namespace App\Identity\Application\ManagePermissionGroups;

use App\Contracts\Security\Permission;
use App\Identity\Application\Audit\SecurityAuditLogger;
use App\Identity\Application\Port\PermissionGroupRepositoryInterface;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Domain\PrivilegeEscalationException;
use App\Identity\Domain\SecurityAuditAction;

final readonly class DeletePermissionGroupHandler
{
    public function __construct(
        private PermissionGroupRepositoryInterface $permissionGroupRepository,
        private UserRepositoryInterface $userRepository,
        private SecurityAuditLogger $auditLogger,
    ) {
    }

    public function handle(DeletePermissionGroupCommand $command): void
    {
        if (!$command->actor->isSuperAdmin() || !$command->actor->hasEffectivePermission(Permission::SystemManagePermissionGroups)) {
            throw new PrivilegeEscalationException('Nur Superadmins duerfen Berechtigungsgruppen loeschen.');
        }

        $group = $this->permissionGroupRepository->findById($command->groupId);
        if ($group === null) {
            throw PermissionGroupNotFoundException::withId($command->groupId);
        }

        if ($group->isSystemDefault()) {
            throw new \InvalidArgumentException('Standard-Berechtigungsgruppen koennen nicht geloescht werden.');
        }

        $deletedId = $group->getId();
        $deletedCode = $group->getCode();
        $deletedName = $group->getName();

        $this->userRepository->clearPermissionGroup($deletedId);
        $this->permissionGroupRepository->delete($group);

        $this->auditLogger->record(
            actor: $command->actor,
            action: SecurityAuditAction::PermissionGroupDeleted,
            targetType: 'permission_group',
            targetId: $deletedId,
            metadata: [
                'code' => $deletedCode,
                'name' => $deletedName,
            ],
        );
    }
}
