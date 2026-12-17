<?php

declare(strict_types=1);

namespace App\Reporting\Application\YearRollover;

use App\Contracts\Facility\FacilityStorageMode;
use App\Contracts\Workspace\WorkspaceSnapshot;

final readonly class ExecuteYearRolloverResult
{
    public function __construct(
        public int $sourceYear,
        public int $targetYear,
        public FacilityStorageMode $storageMode,
        public int $transferredStaffCount,
        public int $skippedInactiveCount,
        public bool $planningYearUpdated,
        public WorkspaceSnapshot $targetSnapshot,
        public string $sourcePeriodKey = '',
        public string $targetPeriodKey = '',
        public string $cutoffDateLabel = '31.12.',
    ) {
    }
}
