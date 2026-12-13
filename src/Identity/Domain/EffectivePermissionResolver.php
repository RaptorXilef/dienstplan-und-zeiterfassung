<?php

declare(strict_types=1);

namespace App\Identity\Domain;

use App\Contracts\Security\DelegationCeiling;
use App\Contracts\Security\Permission;
use App\Contracts\Security\RoleDefaultPermissions;
use App\Contracts\Security\UserRole;

final readonly class EffectivePermissionResolver
{
    /**
     * Computes effective permissions from base permissions (custom permission group if provided,
     * otherwise deterministic RoleDefaultPermissions) union valid per-user delegatedPermissions,
     * strictly clamped to the target role's DelegationCeiling.
     *
     * @param list<Permission>|null $groupPermissions
     * @param list<Permission>      $delegatedPermissions
     *
     * @return list<Permission>
     */
    public static function resolve(
        UserRole $role,
        ?array $groupPermissions = null,
        array $delegatedPermissions = [],
    ): array {
        $base = $groupPermissions ?? RoleDefaultPermissions::forRole($role);
        $delegatable = DelegationCeiling::delegatablePermissionsForRole($role);
        $maxAllowed = DelegationCeiling::maxAllowedPermissionsForRole($role);

        $merged = [];
        foreach ($base as $permission) {
            if (in_array($permission, $maxAllowed, true)) {
                $merged[$permission->value] = $permission;
            }
        }

        foreach ($delegatedPermissions as $permission) {
            if (in_array($permission, $delegatable, true) && in_array($permission, $maxAllowed, true)) {
                $merged[$permission->value] = $permission;
            }
        }

        return array_values($merged);
    }
}
