<?php

declare(strict_types=1);

namespace App\Reporting\Application\AnnualSummary;

use App\Contracts\Facility\FacilityStorageMode;

final readonly class AnnualSummaryView
{
    /**
     * @param list<AnnualSummaryRowView> $rows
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
    ) {
    }
}
