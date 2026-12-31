<?php

declare(strict_types=1);

namespace App\Contracts\Facility;

use App\Contracts\Workspace\RuleTemplateRecord;
use App\Contracts\Workspace\ShiftTimeTemplateRecord;
use App\SharedKernel\Domain\AnnualCutoffDate;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\ScheduleCodeCatalog;
use App\SharedKernel\Domain\ScheduleCodeDefinition;
use App\SharedKernel\Domain\SchedulePublishEmailScope;

/**
 * @phpstan-type KeywordColorGroup array{key: string, label: string, color: string, keywords: list<string>}
 */
final readonly class FacilitySummary
{
    public string $type;
    public string $typeLabel;

    /**
     * @param list<KeywordColorGroup>             $keywordColorGroups
     * @param list<CustomQualificationDefinition> $customQualifications
     * @param list<CustomKitaRoleDefinition>      $customKitaRoles
     * @param list<ScheduleCodeDefinition>        $carrierScheduleCodes
     * @param list<ScheduleCodeDefinition>        $facilityScheduleCodes
     * @param list<ShiftTimeTemplateRecord>       $shiftTimeTemplates
     * @param list<RuleTemplateRecord>            $ruleTemplates
     */
    public function __construct(
        public FacilityId $id,
        public string $name,
        FacilityType|string $type,
        public int $planningYear,
        public BreakCalculationSetting $breakCalculationSetting = BreakCalculationSetting::MinuteExact,
        public int $defaultViewDetailLevel = 3,
        public array $keywordColorGroups = [],
        public ?CarrierId $carrierId = null,
        public bool $timeTrackingEnabled = false,
        public OvertimeCalculationSource $overtimeCalculationSource = OvertimeCalculationSource::TrackedTime,
        public bool $autoApproveHourlyOvertimeReduction = false,
        public int $punchDeviationPromptThresholdMinutes = 5,
        public int $breakGracePeriodMinutes = 10,
        public int $alertWindowDays = 30,
        public int $breakWarningAlertThresholdCount = 3,
        public int $spontaneousOvertimeAlertThresholdMinutes = 120,
        ?string $typeLabel = null,
        public array $customQualifications = [],
        public array $customKitaRoles = [],
        public bool $employeesCanViewTeamSchedule = true,
        public bool $employeesCanViewLivePresence = false,
        public string $kioskCardSortOrder = 'alphabetical',
        public ?int $kioskPinRetentionDays = 30,
        public ?string $kioskCode = null,
        public ?int $kioskIdleTimeoutSecondsOverride = null,
        public AnnualCutoffDate $annualSummaryCutoffDate = new AnnualCutoffDate(),
        public bool $annualSummaryCutoffIsOverridden = false,
        public ?AnnualCutoffDate $carrierAnnualSummaryCutoffDate = null,
        public SchedulePublishEmailScope $effectiveSchedulePublishEmailScope = SchedulePublishEmailScope::OwnOnly,
        public ?SchedulePublishEmailScope $carrierSchedulePublishEmailScope = null,
        public bool $allowFacilityScheduleEmailScopeOverride = true,
        public bool $isSchedulePublishEmailScopeOverridden = false,
        public array $carrierScheduleCodes = [],
        public array $facilityScheduleCodes = [],
        public bool $hasFacilityExportPassword = false,
        public bool $hasCarrierExportPassword = false,
        public ?\DateTimeImmutable $timeTrackingEnabledFrom = null,
        public int $effectiveMaxKarenzDaysPerYear = 3,
        public ?int $carrierDefaultMaxKarenzDaysPerYear = null,
        public bool $isMaxKarenzDaysOverridden = false,
        public bool $effectiveAzvEnabled = true,
        public bool $effectiveRtEnabled = true,
        public bool $effectiveBuEnabled = true,
        public ?bool $carrierDefaultAzvEnabled = null,
        public ?bool $carrierDefaultRtEnabled = null,
        public ?bool $carrierDefaultBuEnabled = null,
        public bool $isAzvEnabledOverridden = false,
        public bool $isRtEnabledOverridden = false,
        public bool $isBuEnabledOverridden = false,
        public bool $allowSystemMailFallback = false,
        public bool $leadApprovalRequired = false,
        public bool $hasLogo = false,
        public ?\DateTimeImmutable $logoUpdatedAt = null,
        public bool $eesVisibleToFacilityLead = true,
        public array $shiftTimeTemplates = [],
        public array $ruleTemplates = [],
        public string $defaultTeamPresenceFilter = 'present_only',
    ) {
        $this->type = FacilityType::normalizeCode($type);
        $this->typeLabel = ($typeLabel !== null && trim($typeLabel) !== '')
            ? trim($typeLabel)
            : FacilityType::fallbackLabel($this->type);
    }

    public function logoVersion(): ?int
    {
        return $this->logoUpdatedAt?->getTimestamp();
    }

    /**
     * @param list<ScheduleCodeDefinition> $snapshotScheduleCodes
     */
    public function effectiveScheduleCodeCatalog(array $snapshotScheduleCodes = []): ScheduleCodeCatalog
    {
        $facilityCodes = $this->facilityScheduleCodes;
        if ($snapshotScheduleCodes !== []) {
            $seenNormalized = [];
            foreach ($facilityCodes as $existing) {
                $seenNormalized[$existing->normalizedCode()] = true;
            }
            foreach ($snapshotScheduleCodes as $snapCode) {
                if (!isset($seenNormalized[$snapCode->normalizedCode()])) {
                    $seenNormalized[$snapCode->normalizedCode()] = true;
                    $facilityCodes[] = $snapCode;
                }
            }
        }

        return ScheduleCodeCatalog::merge(
            carrierCodes: $this->carrierScheduleCodes,
            facilityCodes: $facilityCodes,
        );
    }
}
