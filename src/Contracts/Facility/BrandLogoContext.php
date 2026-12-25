<?php

declare(strict_types=1);

namespace App\Contracts\Facility;

/**
 * @phpstan-type WebBrandLogoItem array{url: string, alt: string, kind: 'carrier'|'facility'}
 * @phpstan-type PdfBrandLogoItem array{dataUri: string, alt: string, kind: 'carrier'|'facility'}
 */
final readonly class BrandLogoContext
{
    public function __construct(
        public ?string $carrierLogoUrl = null,
        public ?string $carrierLogoAlt = null,
        public ?string $carrierLogoDataUri = null,
        public ?string $facilityLogoUrl = null,
        public ?string $facilityLogoAlt = null,
        public ?string $facilityLogoDataUri = null,
        public BrandLogoPlacementOrder $placementOrder = BrandLogoPlacementOrder::CarrierLeft,
    ) {
    }

    public static function empty(): self
    {
        return new self();
    }

    public function hasCarrierLogo(): bool
    {
        return $this->carrierLogoUrl !== null && $this->carrierLogoUrl !== '';
    }

    public function hasFacilityLogo(): bool
    {
        return $this->facilityLogoUrl !== null && $this->facilityLogoUrl !== '';
    }

    public function hasAnyLogo(): bool
    {
        return $this->hasCarrierLogo() || $this->hasFacilityLogo();
    }

    public function hasBothLogos(): bool
    {
        return $this->hasCarrierLogo() && $this->hasFacilityLogo();
    }

    public function hasCarrierPdfLogo(): bool
    {
        return $this->carrierLogoDataUri !== null && $this->carrierLogoDataUri !== '';
    }

    public function hasFacilityPdfLogo(): bool
    {
        return $this->facilityLogoDataUri !== null && $this->facilityLogoDataUri !== '';
    }

    public function hasAnyPdfLogo(): bool
    {
        return $this->hasCarrierPdfLogo() || $this->hasFacilityPdfLogo();
    }

    public function hasBothPdfLogos(): bool
    {
        return $this->hasCarrierPdfLogo() && $this->hasFacilityPdfLogo();
    }

    /**
     * @return array{left: ?WebBrandLogoItem, right: ?WebBrandLogoItem}
     */
    public function orderedWebLogos(): array
    {
        $carrier = $this->hasCarrierLogo()
            ? [
                'url' => (string) $this->carrierLogoUrl,
                'alt' => $this->carrierLogoAlt !== null && $this->carrierLogoAlt !== '' ? $this->carrierLogoAlt : 'Organisationslogo',
                'kind' => 'carrier',
            ]
            : null;

        $facility = $this->hasFacilityLogo()
            ? [
                'url' => (string) $this->facilityLogoUrl,
                'alt' => $this->facilityLogoAlt !== null && $this->facilityLogoAlt !== '' ? $this->facilityLogoAlt : 'Einrichtungslogo',
                'kind' => 'facility',
            ]
            : null;

        if ($carrier !== null && $facility !== null) {
            return $this->placementOrder === BrandLogoPlacementOrder::FacilityLeft
                ? ['left' => $facility, 'right' => $carrier]
                : ['left' => $carrier, 'right' => $facility];
        }

        if ($carrier !== null) {
            return ['left' => $carrier, 'right' => null];
        }

        if ($facility !== null) {
            return ['left' => $facility, 'right' => null];
        }

        return ['left' => null, 'right' => null];
    }

    /**
     * @return array{left: ?PdfBrandLogoItem, right: ?PdfBrandLogoItem}
     */
    public function orderedPdfLogos(): array
    {
        $carrier = $this->hasCarrierPdfLogo()
            ? [
                'dataUri' => (string) $this->carrierLogoDataUri,
                'alt' => $this->carrierLogoAlt !== null && $this->carrierLogoAlt !== '' ? $this->carrierLogoAlt : 'Organisationslogo',
                'kind' => 'carrier',
            ]
            : null;

        $facility = $this->hasFacilityPdfLogo()
            ? [
                'dataUri' => (string) $this->facilityLogoDataUri,
                'alt' => $this->facilityLogoAlt !== null && $this->facilityLogoAlt !== '' ? $this->facilityLogoAlt : 'Einrichtungslogo',
                'kind' => 'facility',
            ]
            : null;

        if ($carrier !== null && $facility !== null) {
            return $this->placementOrder === BrandLogoPlacementOrder::FacilityLeft
                ? ['left' => $facility, 'right' => $carrier]
                : ['left' => $carrier, 'right' => $facility];
        }

        if ($carrier !== null) {
            return ['left' => $carrier, 'right' => null];
        }

        if ($facility !== null) {
            return ['left' => $facility, 'right' => null];
        }

        return ['left' => null, 'right' => null];
    }
}
