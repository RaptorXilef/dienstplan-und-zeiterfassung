<?php

declare(strict_types=1);

namespace App\Facility\Application\UpdateShiftTimeTemplates;

use App\Contracts\Facility\FacilityShiftTimeTemplatesUpdaterInterface;
use App\Contracts\Workspace\ShiftTimeTemplateRecord;
use App\Facility\Application\FacilityNotFoundException;
use App\Facility\Application\Port\FacilityRepositoryInterface;
use App\SharedKernel\Domain\FacilityId;

final readonly class FacilityShiftTimeTemplatesUpdater implements FacilityShiftTimeTemplatesUpdaterInterface
{
    public function __construct(
        private FacilityRepositoryInterface $facilityRepository,
    ) {
    }

    /**
     * @param list<ShiftTimeTemplateRecord> $templates
     */
    public function replaceTemplates(FacilityId $facilityId, array $templates): void
    {
        $facility = $this->facilityRepository->findById($facilityId);
        if ($facility === null) {
            throw FacilityNotFoundException::withId($facilityId);
        }

        $facility->replaceShiftTimeTemplates($templates);
        $this->facilityRepository->save($facility);
    }
}
