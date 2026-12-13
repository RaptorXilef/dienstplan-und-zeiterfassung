<?php

declare(strict_types=1);

namespace App\Facility\Application\UpdateFacilitySettings;

use App\Facility\Application\FacilityNotFoundException;
use App\Facility\Application\Port\FacilityRepositoryInterface;
use App\Facility\Infrastructure\Persistence\Entity\FacilityEntity;

final readonly class UpdateFacilitySettingsHandler
{
    public function __construct(
        private FacilityRepositoryInterface $facilityRepository,
    ) {
    }

    public function handle(UpdateFacilitySettingsCommand $command): FacilityEntity
    {
        $facility = $this->facilityRepository->findById($command->facilityId);
        if ($facility === null) {
            throw FacilityNotFoundException::withId($command->facilityId);
        }

        $facility->updateSettings(
            name: $command->name,
            type: $command->type,
            planningYear: $command->planningYear,
            breakCalculationMode: $command->breakCalculationMode,
            defaultViewDetailLevel: $command->defaultViewDetailLevel,
            keywordColorGroups: $command->keywordColorGroups,
        );

        $this->facilityRepository->save($facility);

        return $facility;
    }
}
