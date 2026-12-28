<?php

declare(strict_types=1);

namespace App\StaffManagement\Application\ListStaffMembers;

use App\Contracts\Workspace\ContractPhaseRecord;
use App\Contracts\Workspace\EducationStatus;
use App\Contracts\Workspace\InactivePeriodRecord;
use App\Contracts\Workspace\NonFacilityDayRuleRecord;
use App\Contracts\Workspace\StaffQualification;
use App\Contracts\Workspace\StaffQualificationAssignmentRecord;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\FlextimeConfig;
use App\SharedKernel\Domain\StaffId;

final readonly class StaffMemberDetailView
{
    /**
     * @param list<AreaId>                                                                           $secondaryAreaIds
     * @param list<string>                                                                           $secondaryAreaNames
     * @param list<ContractPhaseRecord>                                                              $contractPhases
     * @param list<array{label: string, validUntil: ?string, isExpired: bool, isExpiringSoon: bool}> $kitaRoleBadges
     * @param list<InactivePeriodRecord>                                                             $inactivePeriods
     * @param list<StaffQualificationAssignmentRecord>                                               $qualifications
     */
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
        public StaffQualification $qualification = StaffQualification::Fachkraft,
        public bool $isKeyHolder = false,
        public array $secondaryAreaIds = [],
        public array $secondaryAreaNames = [],
        public ?string $shortName = null,
        public ?string $birthDate = null,
        public EducationStatus $educationStatus = EducationStatus::StaatlichAnerkannterErzieher,
        public ?string $educationSpecialization = null,
        public bool $countsAsQualifiedSpecialist = true,
        public ?string $entryDate = null,
        public ?string $exitDate = null,
        public ?string $contractEndDate = null,
        public ?string $probationEndDate = null,
        public float $additionalLeaveDays = 0.0,
        public array $contractPhases = [],
        public ?NonFacilityDayRuleRecord $nonFacilityDayRule = null,
        public array $kitaRoleBadges = [],
        public array $inactivePeriods = [],
        public ?string $currentInactiveReason = null,
        public array $qualifications = [],
        public FlextimeConfig $flextimeConfig = new FlextimeConfig(),
        public bool $remoteWorkAllowed = false,
        public bool $isScheduledInRoster = true,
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

    public function totalAnnualLeaveEntitlement(): float
    {
        return round($this->annualLeaveDays + $this->additionalLeaveDays, 2);
    }
}
