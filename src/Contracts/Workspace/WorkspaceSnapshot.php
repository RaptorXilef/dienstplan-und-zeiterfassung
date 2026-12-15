<?php

declare(strict_types=1);

namespace App\Contracts\Workspace;

use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\CustomKitaRoleDefinition;
use App\Contracts\Facility\CustomQualificationDefinition;
use App\Contracts\Facility\FacilityAreaSummary;
use App\Contracts\Facility\FacilitySummary;
use App\Contracts\Facility\FacilityType;
use App\SharedKernel\Domain\FacilityId;

final readonly class WorkspaceSnapshot
{
    public const string CURRENT_SCHEMA_VERSION = '1.0';
    public const int MIN_PLANNING_YEAR = 2000;
    public const int MAX_PLANNING_YEAR = 2100;

    public string $facilityType;

    /**
     * @var list<FacilityAreaSummary>
     */
    public array $areas;

    /**
     * @var list<StaffMemberRecord>
     */
    public array $staffMembers;

    /**
     * @var list<WeekScheduleRecord>
     */
    public array $weeks;

    /**
     * @param list<FacilityAreaSummary>           $areas
     * @param list<StaffMemberRecord>             $staffMembers
     * @param list<WeekScheduleRecord>            $weeks
     * @param list<CustomQualificationDefinition> $customQualifications
     * @param list<CustomKitaRoleDefinition>      $customKitaRoles
     */
    public function __construct(
        public FacilityId $facilityId,
        public int $planningYear,
        public string $facilityName,
        FacilityType|string $facilityType,
        public BreakCalculationSetting $breakCalculationSetting,
        array $areas = [],
        array $staffMembers = [],
        array $weeks = [],
        public string $schemaVersion = self::CURRENT_SCHEMA_VERSION,
        public ?AutomationConfigRecord $automationConfig = null,
        public array $customQualifications = [],
        public array $customKitaRoles = [],
    ) {
        if ($planningYear < self::MIN_PLANNING_YEAR || $planningYear > self::MAX_PLANNING_YEAR) {
            throw new \InvalidArgumentException(sprintf('Planning year must be between %d and %d, got %d.', self::MIN_PLANNING_YEAR, self::MAX_PLANNING_YEAR, $planningYear));
        }

        if (trim($facilityName) === '') {
            throw new \InvalidArgumentException('Facility name must not be empty.');
        }

        $normalizedType = FacilityType::normalizeCode($facilityType);
        if ($normalizedType === '' || mb_strlen($normalizedType) > 64) {
            throw new \InvalidArgumentException('Facility type code must be between 1 and 64 characters.');
        }
        $this->facilityType = $normalizedType;

        if (trim($schemaVersion) === '') {
            throw new \InvalidArgumentException('Schema version must not be empty.');
        }

        $sortedStaff = $staffMembers;
        usort(
            $sortedStaff,
            static fn (StaffMemberRecord $left, StaffMemberRecord $right): int => [$left->sortOrder, $left->displayName, $left->id->toString()] <=> [$right->sortOrder, $right->displayName, $right->id->toString()],
        );

        $sortedWeeks = $weeks;
        usort(
            $sortedWeeks,
            static fn (WeekScheduleRecord $left, WeekScheduleRecord $right): int => $left->weekNumber <=> $right->weekNumber,
        );

        $this->areas = $areas;
        $this->staffMembers = $sortedStaff;
        $this->weeks = $sortedWeeks;
    }

    /**
     * @param list<FacilityAreaSummary> $areas
     */
    public static function emptyForFacility(FacilitySummary $facility, array $areas = []): self
    {
        return new self(
            facilityId: $facility->id,
            planningYear: $facility->planningYear,
            facilityName: $facility->name,
            facilityType: $facility->type,
            breakCalculationSetting: $facility->breakCalculationSetting,
            areas: $areas,
            staffMembers: [],
            weeks: [],
            schemaVersion: self::CURRENT_SCHEMA_VERSION,
            customQualifications: $facility->customQualifications,
            customKitaRoles: $facility->customKitaRoles,
        );
    }

    /**
     * @param list<StaffMemberRecord> $staffMembers
     */
    public function withStaffMembers(array $staffMembers): self
    {
        return new self(
            facilityId: $this->facilityId,
            planningYear: $this->planningYear,
            facilityName: $this->facilityName,
            facilityType: $this->facilityType,
            breakCalculationSetting: $this->breakCalculationSetting,
            areas: $this->areas,
            staffMembers: $staffMembers,
            weeks: $this->weeks,
            schemaVersion: $this->schemaVersion,
            automationConfig: $this->automationConfig,
            customQualifications: $this->customQualifications,
            customKitaRoles: $this->customKitaRoles,
        );
    }

    /**
     * @param list<WeekScheduleRecord> $weeks
     */
    public function withWeeks(array $weeks): self
    {
        return new self(
            facilityId: $this->facilityId,
            planningYear: $this->planningYear,
            facilityName: $this->facilityName,
            facilityType: $this->facilityType,
            breakCalculationSetting: $this->breakCalculationSetting,
            areas: $this->areas,
            staffMembers: $this->staffMembers,
            weeks: $weeks,
            schemaVersion: $this->schemaVersion,
            automationConfig: $this->automationConfig,
            customQualifications: $this->customQualifications,
            customKitaRoles: $this->customKitaRoles,
        );
    }

    /**
     * @param list<FacilityAreaSummary> $areas
     */
    public function withFacilityMetadata(FacilitySummary $facility, array $areas): self
    {
        return new self(
            facilityId: $facility->id,
            planningYear: $this->planningYear,
            facilityName: $facility->name,
            facilityType: $facility->type,
            breakCalculationSetting: $facility->breakCalculationSetting,
            areas: $areas,
            staffMembers: $this->staffMembers,
            weeks: $this->weeks,
            schemaVersion: $this->schemaVersion,
            automationConfig: $this->automationConfig,
            customQualifications: $facility->customQualifications,
            customKitaRoles: $facility->customKitaRoles,
        );
    }

    public function withAutomationConfig(?AutomationConfigRecord $automationConfig): self
    {
        return new self(
            facilityId: $this->facilityId,
            planningYear: $this->planningYear,
            facilityName: $this->facilityName,
            facilityType: $this->facilityType,
            breakCalculationSetting: $this->breakCalculationSetting,
            areas: $this->areas,
            staffMembers: $this->staffMembers,
            weeks: $this->weeks,
            schemaVersion: $this->schemaVersion,
            automationConfig: $automationConfig,
            customQualifications: $this->customQualifications,
            customKitaRoles: $this->customKitaRoles,
        );
    }
}
