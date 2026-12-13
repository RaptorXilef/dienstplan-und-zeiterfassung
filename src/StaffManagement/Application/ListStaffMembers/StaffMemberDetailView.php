<?php

declare(strict_types=1);

namespace App\StaffManagement\Application\ListStaffMembers;

use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\StaffId;

final readonly class StaffMemberDetailView
{
    public function __construct(
        public StaffId $id,
        public string $displayName,
        public ?string $personnelNumber,
        public ?AreaId $areaId,
        public ?string $areaName,
        public bool $isMinor,
        public int $weeklyWorkDays,
        public float $weeklyHours,
        public float $annualLeaveDays,
        public float $carryoverLeaveDays,
        public int $overtimeCarryoverMinutes,
        public float $azvDays,
        public float $regenerationDays,
        public int $sortOrder,
        public bool $isActive,
    ) {
    }

    public function formatOvertimeCarryover(): string
    {
        $sign = $this->overtimeCarryoverMinutes < 0 ? '-' : '+';
        $absMinutes = abs($this->overtimeCarryoverMinutes);
        $hours = intdiv($absMinutes, 60);
        $minutes = $absMinutes % 60;

        return sprintf('%s%d:%02d h', $sign, $hours, $minutes);
    }
}
