<?php

declare(strict_types=1);

namespace App\Facility\Application\UpdatePlanningYear;

use App\Contracts\Facility\FacilityPlanningYearUpdaterInterface;
use App\Facility\Application\FacilityNotFoundException;
use App\Facility\Application\Port\FacilityRepositoryInterface;
use App\SharedKernel\Domain\FacilityId;

final readonly class FacilityPlanningYearUpdater implements FacilityPlanningYearUpdaterInterface
{
    public function __construct(
        private FacilityRepositoryInterface $facilityRepository,
    ) {
    }

    public function updatePlanningYear(FacilityId $facilityId, int $planningYear): void
    {
        $facility = $this->facilityRepository->findById($facilityId);
        if ($facility === null) {
            throw FacilityNotFoundException::withId($facilityId);
        }

        $facility->updatePlanningYear($planningYear);
        $this->facilityRepository->save($facility);
    }
}
