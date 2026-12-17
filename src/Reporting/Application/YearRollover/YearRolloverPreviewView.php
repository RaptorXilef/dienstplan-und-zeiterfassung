<?php

declare(strict_types=1);

namespace App\Reporting\Application\YearRollover;

use App\Contracts\Facility\FacilityStorageMode;

final readonly class YearRolloverPreviewView
{
    /**
     * @param list<YearRolloverStaffPreview> $staffPreviews
     */
    public function __construct(
        public string $facilityId,
        public string $facilityName,
        public FacilityStorageMode $storageMode,
        public bool $workspaceLoaded,
        public int $sourceYear,
        public int $targetYear,
        public bool $targetYearHasExistingData,
        public int $existingTargetStaffCount,
        public int $existingTargetWeekCount,
        public int $includedStaffCount,
        public int $excludedInactiveCount,
        public YearRolloverOptions $options,
        public array $staffPreviews,
        public string $sourcePeriodKey = '',
        public string $sourcePeriodDisplayLabel = '',
        public string $targetPeriodKey = '',
        public string $targetPeriodDisplayLabel = '',
        public string $cutoffDateLabel = '31.12.',
        public bool $cutoffIsCalendarYear = true,
    ) {
    }
}
