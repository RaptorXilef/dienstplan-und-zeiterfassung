<?php

declare(strict_types=1);

namespace App\Contracts\Security;

final readonly class DelegationCeiling
{
    /**
     * Per-user opt-in permissions that may be delegated on top of a role's base permissions.
     *
     * @return list<Permission>
     */
    public static function delegatablePermissionsForRole(UserRole $role): array
    {
        return match ($role) {
            UserRole::Planer => [
                Permission::StaffCreate,
                Permission::StaffEdit,
                Permission::TimeTrackingEditRetroactive,
                Permission::FacilityExportData,
            ],
            UserRole::Leitung => [
                Permission::FacilityManageMailSettings,
                Permission::FacilityExportData,
            ],
            UserRole::RegionalLead => [
                Permission::FacilityManageMailSettings,
            ],
            UserRole::Carrier => [
                Permission::FacilityCreate,
                Permission::FacilityManageSettings,
                Permission::StaffEdit,
                Permission::StaffDelete,
                Permission::ScheduleEdit,
                Permission::ReportRunYearRollover,
                Permission::TimeTrackingEditRetroactive,
                Permission::AbsenceRequestManage,
                Permission::OvertimeCreditManage,
            ],
            UserRole::SuperAdmin,
            UserRole::Admin,
            UserRole::Mitarbeiter => [],
        };
    }

    /**
     * Absolute ceiling of permissions that a role may EVER possess (even via custom permission groups or delegation).
     *
     * @return list<Permission>
     */
    public static function maxAllowedPermissionsForRole(UserRole $role): array
    {
        return match ($role) {
            UserRole::SuperAdmin => Permission::cases(),
            UserRole::Admin => RoleDefaultPermissions::forRole(UserRole::Admin),
            UserRole::Carrier => self::mergeUnique(
                RoleDefaultPermissions::forRole(UserRole::Carrier),
                self::delegatablePermissionsForRole(UserRole::Carrier),
            ),
            UserRole::RegionalLead => self::mergeUnique(
                RoleDefaultPermissions::forRole(UserRole::RegionalLead),
                self::delegatablePermissionsForRole(UserRole::RegionalLead),
            ),
            UserRole::Leitung => self::mergeUnique(
                RoleDefaultPermissions::forRole(UserRole::Leitung),
                self::delegatablePermissionsForRole(UserRole::Leitung),
            ),
            UserRole::Planer => self::mergeUnique(
                RoleDefaultPermissions::forRole(UserRole::Planer),
                self::delegatablePermissionsForRole(UserRole::Planer),
            ),
            UserRole::Mitarbeiter => RoleDefaultPermissions::forRole(UserRole::Mitarbeiter),
        };
    }

    public static function isDelegatableForRole(UserRole $role, Permission $permission): bool
    {
        return in_array($permission, self::delegatablePermissionsForRole($role), true);
    }

    public static function isAllowedForRole(UserRole $role, Permission $permission): bool
    {
        return in_array($permission, self::maxAllowedPermissionsForRole($role), true);
    }

    /**
     * @param list<Permission> $left
     * @param list<Permission> $right
     *
     * @return list<Permission>
     */
    private static function mergeUnique(array $left, array $right): array
    {
        $unique = [];
        foreach ($left as $permission) {
            $unique[$permission->value] = $permission;
        }
        foreach ($right as $permission) {
            $unique[$permission->value] = $permission;
        }

        return array_values($unique);
    }
}
