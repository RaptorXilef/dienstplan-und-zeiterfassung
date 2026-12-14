<?php

declare(strict_types=1);

namespace App\Identity\Domain;

use App\Contracts\Security\DelegationCeiling;
use App\Contracts\Security\Permission;
use App\Contracts\Security\UserRole;

final readonly class RoleAllowedPermissionsPolicy
{
    /**
     * Returns the exact list of permissions permitted for a given base role.
     *
     * @return list<Permission>
     */
    public function allowedForRole(UserRole $role): array
    {
        return DelegationCeiling::maxAllowedPermissionsForRole($role);
    }

    public function isAllowedForRole(UserRole $role, Permission $permission): bool
    {
        return DelegationCeiling::isAllowedForRole($role, $permission);
    }

    /**
     * @param list<Permission> $permissions
     */
    public function assertAllowedForRole(UserRole $role, array $permissions): void
    {
        foreach ($permissions as $permission) {
            if (!$this->isAllowedForRole($role, $permission)) {
                throw new \InvalidArgumentException(sprintf('Berechtigung "%s" ist fuer die Zielrolle "%s" nicht zulaessig.', $permission->value, $role->label()));
            }
        }
    }

    /**
     * @return list<UserRole>
     */
    public function allowedRolesForPermission(Permission $permission): array
    {
        $roles = [];
        foreach (UserRole::cases() as $role) {
            if ($this->isAllowedForRole($role, $permission)) {
                $roles[] = $role;
            }
        }

        return $roles;
    }
}
