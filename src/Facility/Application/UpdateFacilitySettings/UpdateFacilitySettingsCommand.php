<?php

declare(strict_types=1);

namespace App\Facility\Application\UpdateFacilitySettings;

use App\Contracts\Facility\FacilityType;
use App\Contracts\Facility\OvertimeCalculationSource;
use App\Facility\Application\KeywordColorDefaults;
use App\SharedKernel\Domain\AnnualCutoffDate;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\SchedulePublishEmailScope;

/**
 * @phpstan-import-type KeywordColorGroup from KeywordColorDefaults
 */
final readonly class UpdateFacilitySettingsCommand
{
    public string $type;

    /**
     * @param list<KeywordColorGroup>|null $keywordColorGroups
     */
    public function __construct(
        public FacilityId $facilityId,
        public string $name,
        FacilityType|string $type,
        public int $planningYear,
        public string $breakCalculationMode,
        public int $defaultViewDetailLevel,
        public ?array $keywordColorGroups = null,
        public bool $updateCarrier = false,
        public ?CarrierId $carrierId = null,
        public bool $timeTrackingEnabled = false,
        public OvertimeCalculationSource $overtimeCalculationSource = OvertimeCalculationSource::TrackedTime,
        public bool $autoApproveHourlyOvertimeReduction = false,
        public int $punchDeviationPromptThresholdMinutes = 5,
        public int $breakGracePeriodMinutes = 10,
        public int $alertWindowDays = 30,
        public int $breakWarningAlertThresholdCount = 3,
        public int $spontaneousOvertimeAlertThresholdMinutes = 120,
        public bool $employeesCanViewTeamSchedule = true,
        public bool $employeesCanViewLivePresence = false,
        public string $kioskCardSortOrder = 'alphabetical',
        public ?int $kioskPinRetentionDays = 30,
        public ?string $kioskCode = null,
        public bool $updateKioskCode = false,
        public ?int $kioskIdleTimeoutSecondsOverride = null,
        public bool $updateKioskIdleTimeoutSecondsOverride = false,
        public ?AnnualCutoffDate $annualSummaryCutoffOverride = null,
        public bool $updateAnnualSummaryCutoff = false,
        public ?SchedulePublishEmailScope $schedulePublishEmailScopeOverride = null,
        public bool $updateSchedulePublishEmailScopeOverride = false,
        public ?\DateTimeImmutable $timeTrackingEnabledFrom = null,
        public bool $updateTimeTrackingEnabledFrom = false,
        public ?int $maxKarenzDaysPerYearOverride = null,
        public bool $updateMaxKarenzDaysPerYearOverride = false,
        public ?bool $azvEnabledOverride = null,
        public bool $updateAzvEnabledOverride = false,
        public ?bool $rtEnabledOverride = null,
        public bool $updateRtEnabledOverride = false,
        public ?bool $buEnabledOverride = null,
        public bool $updateBuEnabledOverride = false,
        public bool $eesVisibleToFacilityLead = true,
        public bool $updateEesVisibleToFacilityLead = false,
        public string $defaultTeamPresenceFilter = 'present_only',
    ) {
        $this->type = FacilityType::normalizeCode($type);
    }
}
