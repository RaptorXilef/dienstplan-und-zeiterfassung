<?php

declare(strict_types=1);

namespace App\Contracts\Security;

use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\StartPagePreference;
use App\SharedKernel\Domain\UserId;
use App\SharedKernel\Domain\WorkLocation;

interface AuthenticatedActorInterface
{
    public function getActorUserId(): UserId;

    public function getEmail(): string;

    public function getDisplayName(): string;

    public function getPrimaryRole(): UserRole;

    public function highestRole(): UserRole;

    public function getFacilityId(): ?FacilityId;

    public function carrierId(): ?CarrierId;

    public function getLinkedStaffId(): ?StaffId;

    /**
     * Empty list means unrestricted access across all areas of the assigned facility.
     *
     * @return list<AreaId>
     */
    public function getAllowedAreaIds(): array;

    /**
     * @return list<Permission>
     */
    public function effectivePermissions(): array;

    public function hasEffectivePermission(Permission $permission): bool;

    public function isActive(): bool;

    public function isSuperAdmin(): bool;

    public function isSystemAdmin(): bool;

    public function getPreferredStartPage(): StartPagePreference;

    public function getPreferredWorkLocation(): WorkLocation;

    public function isKioskRemoteToggleAllowed(): bool;
}
