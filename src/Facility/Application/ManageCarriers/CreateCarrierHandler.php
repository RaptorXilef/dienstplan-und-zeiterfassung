<?php

declare(strict_types=1);

namespace App\Facility\Application\ManageCarriers;

use App\Facility\Application\Port\CarrierRepositoryInterface;
use App\Facility\Infrastructure\Persistence\Entity\CarrierEntity;
use App\SharedKernel\Domain\IdGeneratorInterface;

final readonly class CreateCarrierHandler
{
    public function __construct(
        private CarrierRepositoryInterface $carrierRepository,
        private IdGeneratorInterface $idGenerator,
    ) {
    }

    public function handle(CreateCarrierCommand $command): CarrierEntity
    {
        $carrier = new CarrierEntity(
            id: $this->idGenerator->generateCarrierId(),
            name: $command->name,
        );

        $this->carrierRepository->save($carrier);

        return $carrier;
    }
}
