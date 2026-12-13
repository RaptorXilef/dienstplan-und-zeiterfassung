<?php

declare(strict_types=1);

namespace App\Facility\Application\ManageCarriers;

use App\Facility\Application\Port\CarrierRepositoryInterface;
use App\Facility\Infrastructure\Persistence\Entity\CarrierEntity;

final readonly class RenameCarrierHandler
{
    public function __construct(
        private CarrierRepositoryInterface $carrierRepository,
    ) {
    }

    public function handle(RenameCarrierCommand $command): CarrierEntity
    {
        $carrier = $this->carrierRepository->findById($command->carrierId);
        if ($carrier === null) {
            throw CarrierNotFoundException::withId($command->carrierId);
        }

        $carrier->rename($command->name);
        $this->carrierRepository->save($carrier);

        return $carrier;
    }
}
