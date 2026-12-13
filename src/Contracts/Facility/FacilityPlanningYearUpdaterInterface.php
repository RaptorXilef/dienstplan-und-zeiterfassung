<?php

declare(strict_types=1);

namespace App\Contracts\Facility;

use App\SharedKernel\Domain\FacilityId;

interface FacilityPlanningYearUpdaterInterface
{
    public function updatePlanningYear(FacilityId $facilityId, int $planningYear): void;
}
