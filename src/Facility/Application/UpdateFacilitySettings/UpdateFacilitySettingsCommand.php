<?php

declare(strict_types=1);

namespace App\Facility\Application\UpdateFacilitySettings;

use App\Contracts\Facility\FacilityType;
use App\Contracts\Facility\OvertimeCalculationSource;
use App\Facility\Application\KeywordColorDefaults;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;

/**
 * @phpstan-import-type KeywordColorGroup from KeywordColorDefaults
 */
final readonly class UpdateFacilitySettingsCommand
{
    /**
     * @param list<KeywordColorGroup>|null $keywordColorGroups
     */
    public function __construct(
        public FacilityId $facilityId,
        public string $name,
        public FacilityType $type,
        public int $planningYear,
        public string $breakCalculationMode,
        public int $defaultViewDetailLevel,
        public ?array $keywordColorGroups = null,
        public bool $updateCarrier = false,
        public ?CarrierId $carrierId = null,
        public bool $timeTrackingEnabled = false,
        public OvertimeCalculationSource $overtimeCalculationSource = OvertimeCalculationSource::Schedule,
        public bool $autoApproveHourlyOvertimeReduction = false,
        public int $punchDeviationPromptThresholdMinutes = 5,
        public int $breakGracePeriodMinutes = 10,
        public int $alertWindowDays = 30,
        public int $breakWarningAlertThresholdCount = 3,
        public int $spontaneousOvertimeAlertThresholdMinutes = 120,
    ) {
    }
}
