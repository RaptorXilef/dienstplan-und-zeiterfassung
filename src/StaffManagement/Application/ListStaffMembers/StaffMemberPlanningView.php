<?php

declare(strict_types=1);

namespace App\StaffManagement\Application\ListStaffMembers;

use App\Contracts\Workspace\StaffQualification;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\StaffId;

final readonly class StaffMemberPlanningView
{
    /**
     * @param list<AreaId> $secondaryAreaIds
     * @param list<string> $secondaryAreaNames
     */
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
        public StaffQualification $qualification = StaffQualification::Fachkraft,
        public bool $isKeyHolder = false,
        public array $secondaryAreaIds = [],
        public array $secondaryAreaNames = [],
    ) {
    }
}
