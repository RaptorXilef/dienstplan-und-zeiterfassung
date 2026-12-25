<?php

declare(strict_types=1);

namespace App\SharedKernel\Infrastructure\Twig;

use App\Contracts\Facility\CarrierSummary;
use App\Contracts\Facility\OrganizationTerminology;
use App\Contracts\Facility\TerminologyContextProviderInterface;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

final class TerminologyExtension extends AbstractExtension
{
    public function __construct(
        private readonly TerminologyContextProviderInterface $terminologyProvider,
    ) {
    }

    /**
     * @return list<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('org_terms', $this->getOrganizationTerminology(...)),
            new TwigFunction('org_terms_for_carrier', $this->getTerminologyForCarrier(...)),
            new TwigFunction('org_carrier_name', $this->getCarrierNameForFacility(...)),
        ];
    }

    public function getOrganizationTerminology(?string $facilityId = null): OrganizationTerminology
    {
        try {
            if ($facilityId !== null && trim($facilityId) !== '') {
                return $this->terminologyProvider->forFacilityId(FacilityId::fromString($facilityId));
            }

            return $this->terminologyProvider->resolveCurrent();
        } catch (\Throwable) {
            return OrganizationTerminology::default();
        }
    }

    public function getTerminologyForCarrier(CarrierSummary|string|null $carrier): OrganizationTerminology
    {
        try {
            if ($carrier === null) {
                return OrganizationTerminology::default();
            }

            if ($carrier instanceof CarrierSummary) {
                return $this->terminologyProvider->forCarrierSummary($carrier);
            }

            $trimmed = trim($carrier);
            if ($trimmed === '') {
                return OrganizationTerminology::default();
            }

            return $this->terminologyProvider->forCarrierId(CarrierId::fromString($trimmed));
        } catch (\Throwable) {
            return OrganizationTerminology::default();
        }
    }

    public function getCarrierNameForFacility(?string $facilityId): ?string
    {
        try {
            if ($facilityId === null || trim($facilityId) === '') {
                return null;
            }

            return $this->terminologyProvider->carrierNameForFacilityId(FacilityId::fromString($facilityId));
        } catch (\Throwable) {
            return null;
        }
    }
}
