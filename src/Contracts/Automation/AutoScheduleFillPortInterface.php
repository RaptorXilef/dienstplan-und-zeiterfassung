<?php

declare(strict_types=1);

namespace App\Contracts\Automation;

use App\Contracts\Workspace\WorkspaceSnapshot;
use App\SharedKernel\Domain\AreaId;

interface AutoScheduleFillPortInterface
{
    /**
     * Auto-fills open employee slots for a single week in memory while strictly preserving
     * all existing manual shifts, absences, and facility holidays.
     *
     * @param list<AreaId> $allowedAreaIds Empty list means facility-wide scope
     */
    public function fillRemainingForWeek(
        WorkspaceSnapshot $snapshot,
        int $weekNumber,
        array $allowedAreaIds = [],
        bool $includeWeekend = false,
    ): AutoScheduleFillResult;
}
