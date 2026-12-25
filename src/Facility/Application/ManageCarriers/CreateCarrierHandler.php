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
        $normalizedShortCode = CarrierEntity::normalizeShortCode($command->shortCode);
        if ($normalizedShortCode !== null && $this->carrierRepository->findByShortCode($normalizedShortCode) !== null) {
            throw new \InvalidArgumentException(sprintf('Das Traegerkuerzel "%s" wird bereits von einem anderen Traeger verwendet.', $normalizedShortCode));
        }

        $carrier = new CarrierEntity(
            id: $this->idGenerator->generateCarrierId(),
            name: $command->name,
            shortCode: $normalizedShortCode,
            loginDomainSuffix: $command->loginDomainSuffix,
            kioskPinRetentionDays: $command->kioskPinRetentionDays,
            annualSummaryCutoffDate: $command->annualSummaryCutoffDate,
            schedulePublishEmailScope: $command->schedulePublishEmailScope,
            allowFacilityScheduleEmailScopeOverride: $command->allowFacilityScheduleEmailScopeOverride,
            defaultMaxKarenzDaysPerYear: $command->defaultMaxKarenzDaysPerYear,
            defaultAzvEnabled: $command->defaultAzvEnabled,
            defaultRtEnabled: $command->defaultRtEnabled,
            defaultBuEnabled: $command->defaultBuEnabled,
            allowSystemMailFallback: $command->allowSystemMailFallback,
            termOrgSingular: $command->termOrgSingular,
            termOrgPlural: $command->termOrgPlural,
            termRegionSingular: $command->termRegionSingular,
            termRegionPlural: $command->termRegionPlural,
            termUnitSingular: $command->termUnitSingular,
            termUnitPlural: $command->termUnitPlural,
        );

        $this->carrierRepository->save($carrier);

        return $carrier;
    }
}
