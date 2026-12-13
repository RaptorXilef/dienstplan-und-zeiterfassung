<?php

declare(strict_types=1);

namespace App\Contracts\Workspace;

use App\SharedKernel\Domain\FacilityId;

interface PlanningWorkspaceRepositoryInterface
{
    public function load(FacilityId $facilityId, int $planningYear): ?WorkspaceSnapshot;

    public function save(WorkspaceSnapshot $snapshot): void;

    public function delete(FacilityId $facilityId, int $planningYear): void;

    public function hasWorkspace(FacilityId $facilityId, int $planningYear): bool;

    public function isDirty(FacilityId $facilityId, int $planningYear): bool;
}
