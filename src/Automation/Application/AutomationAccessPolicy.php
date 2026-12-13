<?php

declare(strict_types=1);

namespace App\Automation\Application;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\Permission;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\StaffMemberRecord;
use App\SharedKernel\Domain\AreaId;

final readonly class AutomationAccessPolicy
{
    public function canViewAutomation(AuthenticatedActorInterface $actor): bool
    {
        return $actor->hasEffectivePermission(Permission::ScheduleEdit)
            || $actor->hasEffectivePermission(Permission::ScheduleViewSensitive);
    }

    public function canManageFacilityRules(AuthenticatedActorInterface $actor): bool
    {
        if (!$actor->hasEffectivePermission(Permission::ScheduleEdit)) {
            return false;
        }

        if ($actor->highestRole() === UserRole::Planer) {
            return $actor->getAllowedAreaIds() === [];
        }

        return true;
    }

    public function canApplyAutomation(AuthenticatedActorInterface $actor): bool
    {
        return $actor->hasEffectivePermission(Permission::ScheduleEdit);
    }

    /**
     * Empty list means unrestricted facility-wide scope.
     *
     * @return list<AreaId>
     */
    public function allowedAreaIdsForActor(AuthenticatedActorInterface $actor): array
    {
        if ($actor->highestRole() !== UserRole::Planer) {
            return [];
        }

        return $actor->getAllowedAreaIds();
    }

    public function isStaffEditableByActor(AuthenticatedActorInterface $actor, StaffMemberRecord $staff): bool
    {
        if (!$actor->hasEffectivePermission(Permission::ScheduleEdit)) {
            return false;
        }

        $allowedAreaIds = $this->allowedAreaIdsForActor($actor);
        if ($allowedAreaIds === []) {
            return true;
        }

        if ($staff->areaId === null) {
            return false;
        }

        foreach ($allowedAreaIds as $allowedAreaId) {
            if ($allowedAreaId->equals($staff->areaId)) {
                return true;
            }
        }

        return false;
    }
}
