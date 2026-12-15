<?php

declare(strict_types=1);

namespace App\Facility\Application\ManageCustomCatalogs;

use App\Contracts\Facility\CustomQualificationDefinition;
use App\Facility\Application\FacilityNotFoundException;
use App\Facility\Application\Port\FacilityRepositoryInterface;
use App\SharedKernel\Domain\ClockInterface;

final readonly class AddCustomQualificationHandler
{
    public function __construct(
        private FacilityRepositoryInterface $facilityRepository,
        private ClockInterface $clock,
    ) {
    }

    public function handle(AddCustomQualificationCommand $command): CustomQualificationDefinition
    {
        $facility = $this->facilityRepository->findById($command->facilityId);
        if ($facility === null) {
            throw FacilityNotFoundException::withId($command->facilityId);
        }

        $created = $facility->addCustomQualification(
            name: $command->name,
            defaultCountsAsQualifiedSpecialist: $command->defaultCountsAsQualifiedSpecialist,
            now: $this->clock->now(),
        );
        $this->facilityRepository->save($facility);

        return $created;
    }
}
