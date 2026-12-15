<?php

declare(strict_types=1);

namespace App\Facility\Application\ManageCustomCatalogs;

use App\Contracts\Facility\CustomKitaRoleDefinition;
use App\Facility\Application\FacilityNotFoundException;
use App\Facility\Application\Port\FacilityRepositoryInterface;
use App\SharedKernel\Domain\ClockInterface;

final readonly class AddCustomKitaRoleHandler
{
    public function __construct(
        private FacilityRepositoryInterface $facilityRepository,
        private ClockInterface $clock,
    ) {
    }

    public function handle(AddCustomKitaRoleCommand $command): CustomKitaRoleDefinition
    {
        $facility = $this->facilityRepository->findById($command->facilityId);
        if ($facility === null) {
            throw FacilityNotFoundException::withId($command->facilityId);
        }

        $created = $facility->addCustomKitaRole($command->name, $this->clock->now());
        $this->facilityRepository->save($facility);

        return $created;
    }
}
