<?php

declare(strict_types=1);

namespace App\Automation\Domain\AutoSchedule;

use App\Automation\Domain\ApplyConflictMode;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\SharedKernel\Domain\AreaId;

final readonly class AutoScheduleRequest
{
    /**
     * @param list<AreaId> $allowedAreaIds Empty list means unrestricted facility-wide scope
     */
    public function __construct(
        public WorkspaceSnapshot $snapshot,
        public int $fromWeek,
        public int $toWeek,
        public ApplyConflictMode $conflictMode = ApplyConflictMode::PreserveAbsencesAndExisting,
        public array $allowedAreaIds = [],
        public bool $includeWeekend = false,
    ) {
    }
}
