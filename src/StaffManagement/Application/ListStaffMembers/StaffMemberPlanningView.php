<?php

declare(strict_types=1);

namespace App\StaffManagement\Application\ListStaffMembers;

use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\StaffId;

final readonly class StaffMemberPlanningView
{
    public function __construct(
        public StaffId $id,
        public string $displayName,
        public ?AreaId $areaId,
        public ?string $areaName,
        public bool $isMinor,
        public int $weeklyWorkDays,
        public float $weeklyHours,
        public int $sortOrder,
        public bool $isActive,
    ) {
    }
}
