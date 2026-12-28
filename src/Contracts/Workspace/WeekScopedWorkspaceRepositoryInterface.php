<?php

declare(strict_types=1);

namespace App\Contracts\Workspace;

use App\SharedKernel\Domain\FacilityId;

/**
 * Narrow write port for persisting or removing a single ISO week without touching
 * concurrent edits to other weeks, staff members, or annual workspace metadata.
 */
interface WeekScopedWorkspaceRepositoryInterface
{
    public function saveWeek(FacilityId $facilityId, int $planningYear, WeekScheduleRecord $week): void;

    public function deleteWeek(FacilityId $facilityId, int $planningYear, int $weekNumber): void;
}
