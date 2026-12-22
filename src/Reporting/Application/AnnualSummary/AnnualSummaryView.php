<?php

declare(strict_types=1);

namespace App\Reporting\Application\AnnualSummary;

final readonly class AnnualSummaryView
{
    /**
     * @param list<AnnualSummaryRowView>                                                  $rows
     * @param list<array{endYear: int, periodKey: string, displayLabel: string}>          $availablePeriods
     * @param list<array{key: string, code: string, fullName: string, isSensitive: bool}> $customCounterColumns
     */
    public function __construct(
        public string $facilityId,
        public string $facilityName,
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
        public bool $showAzvColumn = true,
        public bool $showRtColumn = true,
        public bool $showBuColumn = true,
        public array $customCounterColumns = [],
    ) {
    }
}
