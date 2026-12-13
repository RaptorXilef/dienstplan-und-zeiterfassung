<?php

declare(strict_types=1);

namespace App\StaffManagement\Application\CreateStaffMember;

use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\FacilityId;

final readonly class CreateStaffMemberCommand
{
    public function __construct(
        public FacilityId $facilityId,
        public string $displayName,
        public ?string $personnelNumber = null,
        public ?AreaId $areaId = null,
        public bool $isMinor = false,
        public int $weeklyWorkDays = 5,
        public float $weeklyHours = 39.0,
        public float $annualLeaveDays = 30.0,
        public float $carryoverLeaveDays = 0.0,
        public int $overtimeCarryoverMinutes = 0,
        public float $azvDays = 0.0,
        public float $regenerationDays = 0.0,
        public bool $isActive = true,
    ) {
    }
}
