<?php

declare(strict_types=1);

namespace App\Identity\Application\CreateUser;

use App\Contracts\Security\UserRole;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;

final readonly class CreateUserCommand
{
    /**
     * @param list<AreaId> $allowedAreaIds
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
    ) {
    }
}
