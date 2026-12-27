<?php

declare(strict_types=1);

namespace App\Contracts\Workspace;

final readonly class FacilityRollupStats
{
    public function __construct(
        public int $activeStaffCount = 0,
        public int $unpublishedCurrentAndNextWeekCount = 0,
    ) {
    }
}
