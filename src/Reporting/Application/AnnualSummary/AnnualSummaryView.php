<?php

declare(strict_types=1);

namespace App\Reporting\Application\AnnualSummary;

use App\Contracts\Facility\FacilityStorageMode;

final readonly class AnnualSummaryView
{
    /**
     * @param list<AnnualSummaryRowView>                                         $rows
     * @param list<array{endYear: int, periodKey: string, displayLabel: string}> $availablePeriods
     */
    public function __construct(
        public string $facilityId,
        public string $facilityName,
        public FacilityStorageMode $storageMode,
        public bool $workspaceLoaded,
        public bool $isDirty,
        public int $year,
        public int $targetRolloverYear,
        public array $rows,
        public AnnualSummaryTotalsView $totals,
        public string $periodKey = '',
        public string $periodDisplayLabel = '',
        public string $periodStartIso = '',
        public string $periodEndIso = '',
        public string $cutoffDateLabel = '31.12.',
        public bool $cutoffIsCalendarYear = true,
        public bool $cutoffIsOverridden = false,
        public string $previousPeriodKey = '',
        public string $nextPeriodKey = '',
        public array $availablePeriods = [],
    ) {
    }
}
