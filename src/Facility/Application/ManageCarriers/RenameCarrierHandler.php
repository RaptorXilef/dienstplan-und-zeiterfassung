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

        if ($command->updateLoginDomain) {
            $normalizedShortCode = CarrierEntity::normalizeShortCode($command->shortCode);
            if ($normalizedShortCode !== null) {
                $existing = $this->carrierRepository->findByShortCode($normalizedShortCode);
                if ($existing !== null && !$existing->getId()->equals($carrier->getId())) {
                    throw new \InvalidArgumentException(sprintf('Das Traegerkuerzel "%s" wird bereits von einem anderen Traeger verwendet.', $normalizedShortCode));
                }
            }

            $carrier->updateDetails($command->name, $normalizedShortCode, $command->loginDomainSuffix);
        } else {
            $carrier->rename($command->name);
        }

        $this->carrierRepository->save($carrier);

        return $carrier;
    }
}
