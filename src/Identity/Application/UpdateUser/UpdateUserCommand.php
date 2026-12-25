<?php

declare(strict_types=1);

namespace App\Identity\Application\UpdateUser;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\Permission;
use App\Contracts\Security\UserRole;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\UserId;

final readonly class UpdateUserCommand
{
    /**
     * @param list<AreaId>     $allowedAreaIds
     * @param list<Permission> $delegatedPermissions
     * @param list<FacilityId> $regionalFacilityIds
     */
    public function __construct(
        public UserId $targetUserId,
        public AuthenticatedActorInterface $actor,
        public string $displayName,
        public UserRole $role,
        public ?FacilityId $facilityId = null,
        public ?CarrierId $carrierId = null,
        public ?StaffId $linkedStaffId = null,
        public array $allowedAreaIds = [],
        public ?string $permissionGroupId = null,
        public array $delegatedPermissions = [],
        public ?string $newPlainPassword = null,
        public ?string $email = null,
        public bool $updateLifecycle = false,
        public ?\DateTimeImmutable $accessEndDate = null,
        public ?\DateTimeImmutable $scheduledDeletionAt = null,
        public ?int $retentionYears = null,
        public ?string $deactivationReason = null,
        public ?bool $isFictionalEmail = null,
        public array $regionalFacilityIds = [],
    ) {
    }
}
