<?php

declare(strict_types=1);

namespace App\Identity\Application\ManagePermissionGroups;

use App\Contracts\Security\Permission;
use App\Identity\Application\Audit\SecurityAuditLogger;
use App\Identity\Application\Port\PermissionGroupRepositoryInterface;
use App\Identity\Domain\PrivilegeEscalationException;
use App\Identity\Domain\RoleAllowedPermissionsPolicy;
use App\Identity\Domain\SecurityAuditAction;
use App\Identity\Infrastructure\Persistence\Entity\PermissionGroupEntity;

final readonly class UpdatePermissionGroupHandler
{
    public function __construct(
        private PermissionGroupRepositoryInterface $permissionGroupRepository,
        private SecurityAuditLogger $auditLogger,
        private RoleAllowedPermissionsPolicy $roleAllowedPermissionsPolicy = new RoleAllowedPermissionsPolicy(),
    ) {
    }

    public function handle(UpdatePermissionGroupCommand $command): PermissionGroupEntity
    {
        if (!$command->actor->isSuperAdmin() || !$command->actor->hasEffectivePermission(Permission::SystemManagePermissionGroups)) {
            throw new PrivilegeEscalationException('Nur Superadmins duerfen Berechtigungsgruppen bearbeiten.');
        }

        $group = $this->permissionGroupRepository->findById($command->groupId);
        if ($group === null) {
            throw PermissionGroupNotFoundException::withId($command->groupId);
        }

        $this->roleAllowedPermissionsPolicy->assertAllowedForRole($group->getTargetRole(), $command->permissions);

        $group->update($command->name, $command->description, $command->permissions);
        $this->permissionGroupRepository->save($group);

        $this->auditLogger->record(
            actor: $command->actor,
            action: SecurityAuditAction::PermissionGroupUpdated,
            targetType: 'permission_group',
            targetId: $group->getId(),
            metadata: [
                'code' => $group->getCode(),
                'name' => $group->getName(),
                'targetRole' => $group->getTargetRole()->value,
                'permissions' => $group->getPermissionValues(),
            ],
        );

        return $group;
    }
}
