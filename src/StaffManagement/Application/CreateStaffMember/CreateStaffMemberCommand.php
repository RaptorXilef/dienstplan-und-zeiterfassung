<?php

declare(strict_types=1);

namespace App\StaffManagement\Application\CreateStaffMember;

use App\Contracts\Workspace\ContractPhaseRecord;
use App\Contracts\Workspace\DailyDistributionMode;
use App\Contracts\Workspace\EducationStatus;
use App\Contracts\Workspace\InactivePeriodRecord;
use App\Contracts\Workspace\KitaRoleAssignmentRecord;
use App\Contracts\Workspace\NonFacilityDayRuleRecord;
use App\Contracts\Workspace\StaffQualification;
use App\Contracts\Workspace\StaffQualificationAssignmentRecord;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\FlextimeConfig;

final readonly class CreateStaffMemberCommand
{
    /**
     * @param list<AreaId>                             $secondaryAreaIds
     * @param list<ContractPhaseRecord>                $contractPhases
     * @param list<KitaRoleAssignmentRecord>           $kitaRoles
     * @param list<InactivePeriodRecord>               $inactivePeriods
     * @param list<StaffQualificationAssignmentRecord> $qualifications
     * @param array<int, float>                        $defaultFixedWeekdayHours
     * @param list<float>                              $defaultFlexibleDailyHourPool
     */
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
        public StaffQualification $qualification = StaffQualification::Fachkraft,
        public bool $isKeyHolder = false,
        public array $secondaryAreaIds = [],
        public ?string $shortName = null,
        public ?string $birthDate = null,
        public ?EducationStatus $educationStatus = null,
        public ?string $educationSpecialization = null,
        public ?bool $countsAsQualifiedSpecialist = null,
        public ?string $entryDate = null,
        public ?string $exitDate = null,
        public ?string $contractEndDate = null,
        public ?string $probationEndDate = null,
        public float $additionalLeaveDays = 0.0,
        public array $contractPhases = [],
        public ?NonFacilityDayRuleRecord $nonFacilityDayRule = null,
        public array $kitaRoles = [],
        public array $inactivePeriods = [],
        public array $qualifications = [],
        public FlextimeConfig $flextimeConfig = new FlextimeConfig(),
        public bool $remoteWorkAllowed = false,
        public DailyDistributionMode $defaultDistributionMode = DailyDistributionMode::Even,
        public array $defaultFixedWeekdayHours = [],
        public bool $isScheduledInRoster = true,
        public array $defaultFlexibleDailyHourPool = [],
    ) {
    }
}
