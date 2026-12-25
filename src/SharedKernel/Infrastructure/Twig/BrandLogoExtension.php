<?php

declare(strict_types=1);

namespace App\SharedKernel\Infrastructure\Twig;

use App\Contracts\Facility\BrandLogoContext;
use App\Contracts\Facility\BrandLogoProviderInterface;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

final class BrandLogoExtension extends AbstractExtension
{
    public function __construct(
        private readonly BrandLogoProviderInterface $brandLogoProvider,
    ) {
    }

    /**
     * @return list<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('brand_logos', $this->getBrandLogos(...)),
            new TwigFunction('brand_logos_pdf', $this->getBrandLogosForPdf(...)),
        ];
    }

    public function getBrandLogos(?string $facilityId = null, ?string $carrierId = null): BrandLogoContext
    {
        return $this->resolve($facilityId, $carrierId, includeDataUri: false);
    }

    public function getBrandLogosForPdf(?string $facilityId = null, ?string $carrierId = null): BrandLogoContext
    {
        return $this->resolve($facilityId, $carrierId, includeDataUri: true);
    }

    private function resolve(?string $facilityId, ?string $carrierId, bool $includeDataUri): BrandLogoContext
    {
        try {
            if ($facilityId !== null && trim($facilityId) !== '') {
                return $this->brandLogoProvider->forFacilityId(
                    FacilityId::fromString($facilityId),
                    includeDataUri: $includeDataUri,
                );
            }

            if ($carrierId !== null && trim($carrierId) !== '') {
                return $this->brandLogoProvider->forCarrierId(
                    CarrierId::fromString($carrierId),
                    includeDataUri: $includeDataUri,
                );
            }

            return $this->brandLogoProvider->resolveCurrent(includeDataUri: $includeDataUri);
        } catch (\Throwable) {
            return BrandLogoContext::empty();
        }
    }
}
