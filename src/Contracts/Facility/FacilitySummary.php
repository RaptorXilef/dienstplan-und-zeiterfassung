<?php

declare(strict_types=1);

namespace App\Contracts\Facility;

use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;

/**
 * @phpstan-type KeywordColorGroup array{key: string, label: string, color: string, keywords: list<string>}
 */
final readonly class FacilitySummary
{
    /**
     * @param list<KeywordColorGroup> $keywordColorGroups
     */
    public function __construct(
        public FacilityId $id,
        public string $name,
        public FacilityType $type,
        public int $planningYear,
        public FacilityStorageMode $storageMode,
        public BreakCalculationSetting $breakCalculationSetting = BreakCalculationSetting::MinuteExact,
        public int $defaultViewDetailLevel = 3,
        public array $keywordColorGroups = [],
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
