<?php

declare(strict_types=1);

namespace App\Facility\Application\ManageTerminology;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\SecurityAuditRecorderInterface;
use App\Facility\Application\ManageCarriers\CarrierNotFoundException;
use App\Facility\Application\Port\CarrierRepositoryInterface;
use App\Facility\Infrastructure\Persistence\Entity\CarrierEntity;
use App\SharedKernel\Domain\CarrierId;

final readonly class UpdateCarrierTerminologyHandler
{
    public function __construct(
        private CarrierRepositoryInterface $carrierRepository,
        private SecurityAuditRecorderInterface $auditRecorder,
    ) {
    }

    public function handle(
        CarrierId $carrierId,
        ?string $orgSingular,
        ?string $orgPlural,
        ?string $regionSingular,
        ?string $regionPlural,
        ?string $unitSingular,
        ?string $unitPlural,
        AuthenticatedActorInterface $actor,
    ): CarrierEntity {
        $carrier = $this->carrierRepository->findById($carrierId);
        if ($carrier === null) {
            throw CarrierNotFoundException::withId($carrierId);
        }

        $previous = $carrier->getTerminology();
        $carrier->setTerminologyOverrides(
            orgSingular: $orgSingular,
            orgPlural: $orgPlural,
            regionSingular: $regionSingular,
            regionPlural: $regionPlural,
            unitSingular: $unitSingular,
            unitPlural: $unitPlural,
        );
        $this->carrierRepository->save($carrier);

        $current = $carrier->getTerminology();
        if ($previous->summaryLabel() !== $current->summaryLabel() || $previous->orgPlural !== $current->orgPlural || $previous->regionPlural !== $current->regionPlural || $previous->unitPlural !== $current->unitPlural) {
            $this->auditRecorder->recordAuditEvent(
                actor: $actor,
                action: 'carrier.terminology_updated',
                targetType: 'carrier',
                targetId: $carrier->getIdString(),
                metadata: [
                    'carrier_name' => $carrier->getName(),
                    'previous' => $previous->summaryLabel(),
                    'current' => $current->summaryLabel(),
                    'is_default' => $current->isDefault(),
                ],
            );
        }

        return $carrier;
    }
}
