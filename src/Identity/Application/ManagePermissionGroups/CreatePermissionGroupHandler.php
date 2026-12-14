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
use App\SharedKernel\Domain\IdGeneratorInterface;

final readonly class CreatePermissionGroupHandler
{
    public function __construct(
        private PermissionGroupRepositoryInterface $permissionGroupRepository,
        private IdGeneratorInterface $idGenerator,
        private SecurityAuditLogger $auditLogger,
        private RoleAllowedPermissionsPolicy $roleAllowedPermissionsPolicy = new RoleAllowedPermissionsPolicy(),
    ) {
    }

    public function handle(CreatePermissionGroupCommand $command): PermissionGroupEntity
    {
        if (!$command->actor->isSuperAdmin() || !$command->actor->hasEffectivePermission(Permission::SystemManagePermissionGroups)) {
            throw new PrivilegeEscalationException('Nur Superadmins duerfen Berechtigungsgruppen anlegen.');
        }

        $this->roleAllowedPermissionsPolicy->assertAllowedForRole($command->targetRole, $command->permissions);

        $normalizedCode = PermissionGroupEntity::normalizeCode($command->code);
        if ($this->permissionGroupRepository->findByCode($normalizedCode) !== null) {
            throw new \InvalidArgumentException(sprintf('Eine Berechtigungsgruppe mit dem Code "%s" existiert bereits.', $normalizedCode));
        }

        $group = new PermissionGroupEntity(
            id: $this->idGenerator->generateUuidV7(),
            code: $normalizedCode,
            name: $command->name,
            description: $command->description,
            targetRole: $command->targetRole,
            permissions: $command->permissions,
            isSystemDefault: $command->isSystemDefault,
        );

        $this->permissionGroupRepository->save($group);

        $this->auditLogger->record(
            actor: $command->actor,
            action: SecurityAuditAction::PermissionGroupCreated,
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
