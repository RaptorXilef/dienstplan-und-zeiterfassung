<?php

declare(strict_types=1);

namespace App\Facility\Application\ManageCustomCatalogs;

use App\Facility\Application\FacilityNotFoundException;
use App\Facility\Application\Port\FacilityRepositoryInterface;
use App\SharedKernel\Domain\ClockInterface;

final readonly class RemoveCustomKitaRoleHandler
{
    public function __construct(
        private FacilityRepositoryInterface $facilityRepository,
        private ClockInterface $clock,
    ) {
    }

    public function handle(RemoveCustomKitaRoleCommand $command): void
    {
        $facility = $this->facilityRepository->findById($command->facilityId);
        if ($facility === null) {
            throw FacilityNotFoundException::withId($command->facilityId);
        }

        $facility->removeCustomKitaRole($command->code, $this->clock->now());
        $this->facilityRepository->save($facility);
    }
}
