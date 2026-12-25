<?php

declare(strict_types=1);

namespace App\Facility\Infrastructure\Persistence;

use App\Contracts\Facility\CarrierDirectoryInterface;
use App\Contracts\Facility\CarrierSummary;
use App\Facility\Application\Port\CarrierRepositoryInterface;
use App\Facility\Infrastructure\Persistence\Entity\CarrierEntity;
use App\SharedKernel\Domain\CarrierId;

final readonly class DoctrineCarrierDirectory implements CarrierDirectoryInterface
{
    public function __construct(
        private CarrierRepositoryInterface $carrierRepository,
    ) {
    }

    public function findById(CarrierId $carrierId): ?CarrierSummary
    {
        $carrier = $this->carrierRepository->findById($carrierId);
        if ($carrier === null) {
            return null;
        }

        return new CarrierSummary(
            id: $carrier->getId(),
            name: $carrier->getName(),
            shortCode: $carrier->getShortCode(),
            loginDomainSuffix: $carrier->getLoginDomainSuffix(),
            kioskPinRetentionDays: $carrier->getKioskPinRetentionDays(),
            annualSummaryCutoffDate: $carrier->getAnnualSummaryCutoffDate(),
            schedulePublishEmailScope: $carrier->getSchedulePublishEmailScope(),
            allowFacilityScheduleEmailScopeOverride: $carrier->allowFacilityScheduleEmailScopeOverride(),
            defaultMaxKarenzDaysPerYear: $carrier->getDefaultMaxKarenzDaysPerYear(),
            defaultAzvEnabled: $carrier->isDefaultAzvEnabled(),
            defaultRtEnabled: $carrier->isDefaultRtEnabled(),
            defaultBuEnabled: $carrier->isDefaultBuEnabled(),
            allowSystemMailFallback: $carrier->isSystemMailFallbackAllowed(),
            terminology: $carrier->getTerminology(),
            hasLogo: $carrier->hasLogo(),
            logoUpdatedAt: $carrier->getLogoUpdatedAt(),
            logoPlacementOrder: $carrier->getLogoPlacementOrder(),
            eesVisibleToCarrier: $carrier->isEesVisibleToCarrier(),
            eesVisibleToRegionalLead: $carrier->isEesVisibleToRegionalLead(),
            eesVisibleToFacilityLead: $carrier->isEesVisibleToFacilityLead(),
        );
    }

    public function findAllSummaries(): array
    {
        return array_map(
            static fn (CarrierEntity $carrier): CarrierSummary => new CarrierSummary(
                id: $carrier->getId(),
                name: $carrier->getName(),
                shortCode: $carrier->getShortCode(),
                loginDomainSuffix: $carrier->getLoginDomainSuffix(),
                kioskPinRetentionDays: $carrier->getKioskPinRetentionDays(),
                annualSummaryCutoffDate: $carrier->getAnnualSummaryCutoffDate(),
                schedulePublishEmailScope: $carrier->getSchedulePublishEmailScope(),
                allowFacilityScheduleEmailScopeOverride: $carrier->allowFacilityScheduleEmailScopeOverride(),
                defaultMaxKarenzDaysPerYear: $carrier->getDefaultMaxKarenzDaysPerYear(),
                defaultAzvEnabled: $carrier->isDefaultAzvEnabled(),
                defaultRtEnabled: $carrier->isDefaultRtEnabled(),
                defaultBuEnabled: $carrier->isDefaultBuEnabled(),
                allowSystemMailFallback: $carrier->isSystemMailFallbackAllowed(),
                terminology: $carrier->getTerminology(),
                hasLogo: $carrier->hasLogo(),
                logoUpdatedAt: $carrier->getLogoUpdatedAt(),
                logoPlacementOrder: $carrier->getLogoPlacementOrder(),
                eesVisibleToCarrier: $carrier->isEesVisibleToCarrier(),
                eesVisibleToRegionalLead: $carrier->isEesVisibleToRegionalLead(),
                eesVisibleToFacilityLead: $carrier->isEesVisibleToFacilityLead(),
            ),
            $this->carrierRepository->findAllOrdered(),
        );
    }
}
