<?php

declare(strict_types=1);

namespace App\Contracts\Security;

use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\UserId;

interface AuthenticatedActorInterface
{
    public function getActorUserId(): UserId;

    public function getEmail(): string;

    public function getDisplayName(): string;

    public function getPrimaryRole(): UserRole;

    public function getFacilityId(): ?FacilityId;

    public function getLinkedStaffId(): ?StaffId;

    /**
     * Empty list means unrestricted access across all areas of the assigned facility.
     *
     * @return list<AreaId>
     */
    public function getAllowedAreaIds(): array;

    public function isActive(): bool;

    public function isSystemAdmin(): bool;
}
