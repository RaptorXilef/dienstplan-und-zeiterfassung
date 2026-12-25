<?php

declare(strict_types=1);

namespace App\Identity\Application\CreateUser;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\Permission;
use App\Contracts\Security\UserRole;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;

final readonly class CreateUserCommand
{
    /**
     * @param list<AreaId>         $allowedAreaIds
     * @param list<Permission>     $delegatedPermissions
     * @param array<string, mixed> $auditMetadata
     * @param list<FacilityId>     $regionalFacilityIds
     */
    public function __construct(
        public string $email,
        public string $displayName,
        public string $plainPassword,
        public UserRole $role,
        public ?FacilityId $facilityId = null,
        public ?StaffId $linkedStaffId = null,
        public array $allowedAreaIds = [],
        public bool $isActive = true,
        public ?CarrierId $carrierId = null,
        public ?string $permissionGroupId = null,
        public array $delegatedPermissions = [],
        public ?AuthenticatedActorInterface $actor = null,
        public bool $isFictionalEmail = false,
        public bool $mustChangePassword = false,
        public array $auditMetadata = [],
        public array $regionalFacilityIds = [],
    ) {
    }
}
