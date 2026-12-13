<?php

declare(strict_types=1);

namespace App\StaffManagement\Application\UpdateStaffMember;

use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;

final readonly class UpdateStaffMemberCommand
{
    public function __construct(
        public FacilityId $facilityId,
        public StaffId $staffId,
        public string $displayName,
        public ?string $personnelNumber,
        public ?AreaId $areaId,
        public bool $isMinor,
        public int $weeklyWorkDays,
        public float $weeklyHours,
        public float $annualLeaveDays,
        public float $carryoverLeaveDays,
        public int $overtimeCarryoverMinutes,
        public float $azvDays,
        public float $regenerationDays,
        public bool $isActive,
    ) {
    }
}
