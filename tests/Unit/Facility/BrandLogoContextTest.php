<?php

declare(strict_types=1);

namespace App\Tests\Unit\Facility;

use App\Contracts\Facility\BrandLogoContext;
use App\Contracts\Facility\BrandLogoPlacementOrder;
use PHPUnit\Framework\TestCase;

final class BrandLogoContextTest extends TestCase
{
    public function testEmptyContextHasNoLogos(): void
    {
        $context = BrandLogoContext::empty();

        self::assertFalse($context->hasCarrierLogo());
        self::assertFalse($context->hasFacilityLogo());
        self::assertFalse($context->hasAnyLogo());
        self::assertFalse($context->hasBothLogos());
        self::assertFalse($context->hasAnyPdfLogo());
        self::assertFalse($context->hasBothPdfLogos());
        self::assertSame(['left' => null, 'right' => null], $context->orderedWebLogos());
        self::assertSame(['left' => null, 'right' => null], $context->orderedPdfLogos());
    }

    public function testBothLogosRespectCarrierLeftDefaultOrder(): void
    {
        $context = new BrandLogoContext(
            carrierLogoUrl: '/carriers/1/logo?v=10',
            carrierLogoAlt: 'Logo Traeger A',
            carrierLogoDataUri: 'data:image/png;base64,AAA',
            facilityLogoUrl: '/facilities/2/logo?v=20',
            facilityLogoAlt: 'Logo Kita B',
            facilityLogoDataUri: 'data:image/png;base64,BBB',
            placementOrder: BrandLogoPlacementOrder::CarrierLeft,
        );

        self::assertTrue($context->hasBothLogos());
        self::assertTrue($context->hasBothPdfLogos());

        $web = $context->orderedWebLogos();
        self::assertNotNull($web['left']);
        self::assertNotNull($web['right']);
        self::assertSame('carrier', $web['left']['kind']);
        self::assertSame('/carriers/1/logo?v=10', $web['left']['url']);
        self::assertSame('facility', $web['right']['kind']);
        self::assertSame('/facilities/2/logo?v=20', $web['right']['url']);

        $pdf = $context->orderedPdfLogos();
        self::assertNotNull($pdf['left']);
        self::assertNotNull($pdf['right']);
        self::assertSame('carrier', $pdf['left']['kind']);
        self::assertSame('data:image/png;base64,AAA', $pdf['left']['dataUri']);
        self::assertSame('facility', $pdf['right']['kind']);
        self::assertSame('data:image/png;base64,BBB', $pdf['right']['dataUri']);
    }

    public function testBothLogosRespectFacilityLeftOrder(): void
    {
        $context = new BrandLogoContext(
            carrierLogoUrl: '/carriers/1/logo?v=10',
            carrierLogoAlt: 'Logo Traeger A',
            carrierLogoDataUri: 'data:image/png;base64,AAA',
            facilityLogoUrl: '/facilities/2/logo?v=20',
            facilityLogoAlt: 'Logo Kita B',
            facilityLogoDataUri: 'data:image/png;base64,BBB',
            placementOrder: BrandLogoPlacementOrder::FacilityLeft,
        );

        $web = $context->orderedWebLogos();
        self::assertSame('facility', $web['left']['kind'] ?? null);
        self::assertSame('carrier', $web['right']['kind'] ?? null);

        $pdf = $context->orderedPdfLogos();
        self::assertSame('facility', $pdf['left']['kind'] ?? null);
        self::assertSame('carrier', $pdf['right']['kind'] ?? null);
    }

    public function testSingleLogoAlwaysUsesLeftSlotWithoutEmptyRightSlot(): void
    {
        $carrierOnly = new BrandLogoContext(
            carrierLogoUrl: '/carriers/1/logo',
            carrierLogoAlt: 'Logo Traeger A',
            carrierLogoDataUri: 'data:image/png;base64,AAA',
            placementOrder: BrandLogoPlacementOrder::FacilityLeft,
        );

        self::assertTrue($carrierOnly->hasAnyLogo());
        self::assertFalse($carrierOnly->hasBothLogos());
        self::assertSame('carrier', $carrierOnly->orderedWebLogos()['left']['kind'] ?? null);
        self::assertNull($carrierOnly->orderedWebLogos()['right']);
        self::assertSame('carrier', $carrierOnly->orderedPdfLogos()['left']['kind'] ?? null);
        self::assertNull($carrierOnly->orderedPdfLogos()['right']);

        $facilityOnly = new BrandLogoContext(
            facilityLogoUrl: '/facilities/2/logo',
            facilityLogoAlt: 'Logo Kita B',
            facilityLogoDataUri: 'data:image/png;base64,BBB',
            placementOrder: BrandLogoPlacementOrder::CarrierLeft,
        );

        self::assertTrue($facilityOnly->hasAnyLogo());
        self::assertFalse($facilityOnly->hasBothLogos());
        self::assertSame('facility', $facilityOnly->orderedWebLogos()['left']['kind'] ?? null);
        self::assertNull($facilityOnly->orderedWebLogos()['right']);
        self::assertSame('facility', $facilityOnly->orderedPdfLogos()['left']['kind'] ?? null);
        self::assertNull($facilityOnly->orderedPdfLogos()['right']);
    }
}
