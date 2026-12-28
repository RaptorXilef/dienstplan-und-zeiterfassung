<?php

declare(strict_types=1);

namespace App\StaffManagement\Application\ListStaffMembers;

use App\Contracts\Workspace\ContractPhaseRecord;
use App\Contracts\Workspace\EducationStatus;
use App\Contracts\Workspace\NonFacilityDayRuleRecord;
use App\Contracts\Workspace\StaffQualification;
use App\Contracts\Workspace\StaffQualificationAssignmentRecord;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\FlextimeConfig;
use App\SharedKernel\Domain\StaffId;

final readonly class StaffMemberPlanningView
{
    /**
     * @param list<AreaId>                             $secondaryAreaIds
     * @param list<string>                             $secondaryAreaNames
     * @param list<ContractPhaseRecord>                $contractPhases
     * @param list<string>                             $kitaRoleLabels
     * @param list<StaffQualificationAssignmentRecord> $qualifications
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
        public ?string $shortName = null,
        public EducationStatus $educationStatus = EducationStatus::StaatlichAnerkannterErzieher,
        public ?string $educationSpecialization = null,
        public bool $countsAsQualifiedSpecialist = true,
        public ?string $entryDate = null,
        public ?string $exitDate = null,
        public array $contractPhases = [],
        public ?NonFacilityDayRuleRecord $nonFacilityDayRule = null,
        public array $kitaRoleLabels = [],
        public ?string $currentInactiveStatus = null,
        public array $qualifications = [],
        public FlextimeConfig $flextimeConfig = new FlextimeConfig(),
        public bool $remoteWorkAllowed = false,
        public bool $isScheduledInRoster = true,
    ) {
    }
}
