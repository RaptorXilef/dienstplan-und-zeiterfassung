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
use App\SharedKernel\Domain\ScheduleCodeDefinition;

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
     * Additional planning years bundled alongside the primary planningYear (multi-year workspace support).
     *
     * @var array<int, WorkspaceYearData>
     */
    public array $additionalYears;

    /**
     * Manual audit-safe overtime credits whose creditDate falls in this snapshot's calendar year.
     *
     * @var list<OvertimeCreditRecord>
     */
    public array $overtimeCredits;

    /**
     * @param list<FacilityAreaSummary>           $areas
     * @param list<StaffMemberRecord>             $staffMembers
     * @param list<WeekScheduleRecord>            $weeks
     * @param list<CustomQualificationDefinition> $customQualifications
     * @param list<CustomKitaRoleDefinition>      $customKitaRoles
     * @param array<int, WorkspaceYearData>       $additionalYears
     * @param list<OvertimeCreditRecord>          $overtimeCredits
     * @param list<ScheduleCodeDefinition>        $scheduleCodeTemplates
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
        array $additionalYears = [],
        array $overtimeCredits = [],
        public array $scheduleCodeTemplates = [],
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

        $normalizedAdditionalYears = [];
        foreach ($additionalYears as $yearBucket) {
            if ($yearBucket->planningYear === $planningYear) {
                continue;
            }
            $normalizedAdditionalYears[$yearBucket->planningYear] = $yearBucket;
        }
        ksort($normalizedAdditionalYears);

        $sortedCredits = $overtimeCredits;
        usort(
            $sortedCredits,
            static fn (OvertimeCreditRecord $left, OvertimeCreditRecord $right): int => [$right->creditDate, $right->grantedAt->getTimestamp(), $left->id] <=> [$left->creditDate, $left->grantedAt->getTimestamp(), $right->id],
        );

        $this->areas = $areas;
        $this->staffMembers = $sortedStaff;
        $this->weeks = $sortedWeeks;
        $this->additionalYears = $normalizedAdditionalYears;
        $this->overtimeCredits = $sortedCredits;
    }

    /**
     * @param list<FacilityAreaSummary> $areas
     */
    public static function emptyForFacility(FacilitySummary $facility, array $areas = [], ?int $planningYear = null): self
    {
        return new self(
            facilityId: $facility->id,
            planningYear: $planningYear ?? $facility->planningYear,
            facilityName: $facility->name,
            facilityType: $facility->type,
            breakCalculationSetting: $facility->breakCalculationSetting,
            areas: $areas,
            staffMembers: [],
            weeks: [],
            schemaVersion: self::CURRENT_SCHEMA_VERSION,
            customQualifications: $facility->customQualifications,
            customKitaRoles: $facility->customKitaRoles,
            scheduleCodeTemplates: $facility->facilityScheduleCodes,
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
            additionalYears: $this->additionalYears,
            overtimeCredits: $this->overtimeCredits,
            scheduleCodeTemplates: $this->scheduleCodeTemplates,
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
            additionalYears: $this->additionalYears,
            overtimeCredits: $this->overtimeCredits,
            scheduleCodeTemplates: $this->scheduleCodeTemplates,
        );
    }

    /**
     * @param list<FacilityAreaSummary> $areas
     */
    public function withFacilityMetadata(FacilitySummary $facility, array $areas): self
    {
        $resolvedTemplates = $facility->facilityScheduleCodes !== []
            ? $facility->facilityScheduleCodes
            : $this->scheduleCodeTemplates;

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
            additionalYears: $this->additionalYears,
            overtimeCredits: $this->overtimeCredits,
            scheduleCodeTemplates: $resolvedTemplates,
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
            additionalYears: $this->additionalYears,
            overtimeCredits: $this->overtimeCredits,
            scheduleCodeTemplates: $this->scheduleCodeTemplates,
        );
    }

    /**
     * @param array<int, WorkspaceYearData> $additionalYears
     */
    public function withAdditionalYears(array $additionalYears): self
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
            automationConfig: $this->automationConfig,
            customQualifications: $this->customQualifications,
            customKitaRoles: $this->customKitaRoles,
            additionalYears: $additionalYears,
            overtimeCredits: $this->overtimeCredits,
            scheduleCodeTemplates: $this->scheduleCodeTemplates,
        );
    }

    /**
     * @param list<OvertimeCreditRecord> $overtimeCredits
     */
    public function withOvertimeCredits(array $overtimeCredits): self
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
            automationConfig: $this->automationConfig,
            customQualifications: $this->customQualifications,
            customKitaRoles: $this->customKitaRoles,
            additionalYears: $this->additionalYears,
            overtimeCredits: $overtimeCredits,
            scheduleCodeTemplates: $this->scheduleCodeTemplates,
        );
    }

    /**
     * @param list<ScheduleCodeDefinition> $scheduleCodeTemplates
     */
    public function withScheduleCodeTemplates(array $scheduleCodeTemplates): self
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
            automationConfig: $this->automationConfig,
            customQualifications: $this->customQualifications,
            customKitaRoles: $this->customKitaRoles,
            additionalYears: $this->additionalYears,
            overtimeCredits: $this->overtimeCredits,
            scheduleCodeTemplates: $scheduleCodeTemplates,
        );
    }

    public function extractYearSnapshot(int $year): ?self
    {
        if ($year === $this->planningYear) {
            return $this->additionalYears === [] ? $this : $this->withAdditionalYears([]);
        }

        $bucket = $this->additionalYears[$year] ?? null;
        if ($bucket === null) {
            return null;
        }

        return new self(
            facilityId: $this->facilityId,
            planningYear: $bucket->planningYear,
            facilityName: $this->facilityName,
            facilityType: $this->facilityType,
            breakCalculationSetting: $this->breakCalculationSetting,
            areas: $this->areas,
            staffMembers: $bucket->staffMembers,
            weeks: $bucket->weeks,
            schemaVersion: $this->schemaVersion,
            automationConfig: $bucket->automationConfig,
            customQualifications: $this->customQualifications,
            customKitaRoles: $this->customKitaRoles,
            overtimeCredits: $bucket->overtimeCredits,
            scheduleCodeTemplates: $this->scheduleCodeTemplates,
        );
    }

    /**
     * @return list<int>
     */
    public function includedYears(): array
    {
        $years = [$this->planningYear, ...array_keys($this->additionalYears)];
        $unique = array_values(array_unique($years));
        sort($unique);

        return $unique;
    }
}
