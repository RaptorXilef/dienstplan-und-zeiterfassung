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

    public function testSingleLogoStrictlyRespectsConfiguredLeftRightSlot(): void
    {
        $carrierOnlyLeft = new BrandLogoContext(
            carrierLogoUrl: '/carriers/1/logo',
            carrierLogoAlt: 'Logo Traeger A',
            carrierLogoDataUri: 'data:image/png;base64,AAA',
            placementOrder: BrandLogoPlacementOrder::CarrierLeft,
        );

        self::assertTrue($carrierOnlyLeft->hasAnyLogo());
        self::assertFalse($carrierOnlyLeft->hasBothLogos());
        self::assertSame('carrier', $carrierOnlyLeft->orderedWebLogos()['left']['kind'] ?? null);
        self::assertNull($carrierOnlyLeft->orderedWebLogos()['right']);
        self::assertSame('carrier', $carrierOnlyLeft->orderedPdfLogos()['left']['kind'] ?? null);
        self::assertNull($carrierOnlyLeft->orderedPdfLogos()['right']);

        $carrierOnlyRight = new BrandLogoContext(
            carrierLogoUrl: '/carriers/1/logo',
            carrierLogoAlt: 'Logo Traeger A',
            carrierLogoDataUri: 'data:image/png;base64,AAA',
            placementOrder: BrandLogoPlacementOrder::FacilityLeft,
        );

        self::assertTrue($carrierOnlyRight->hasAnyLogo());
        self::assertFalse($carrierOnlyRight->hasBothLogos());
        self::assertNull($carrierOnlyRight->orderedWebLogos()['left']);
        self::assertSame('carrier', $carrierOnlyRight->orderedWebLogos()['right']['kind'] ?? null);
        self::assertNull($carrierOnlyRight->orderedPdfLogos()['left']);
        self::assertSame('carrier', $carrierOnlyRight->orderedPdfLogos()['right']['kind'] ?? null);

        $facilityOnlyRight = new BrandLogoContext(
            facilityLogoUrl: '/facilities/2/logo',
            facilityLogoAlt: 'Logo Kita B',
            facilityLogoDataUri: 'data:image/png;base64,BBB',
            placementOrder: BrandLogoPlacementOrder::CarrierLeft,
        );

        self::assertTrue($facilityOnlyRight->hasAnyLogo());
        self::assertFalse($facilityOnlyRight->hasBothLogos());
        self::assertNull($facilityOnlyRight->orderedWebLogos()['left']);
        self::assertSame('facility', $facilityOnlyRight->orderedWebLogos()['right']['kind'] ?? null);
        self::assertNull($facilityOnlyRight->orderedPdfLogos()['left']);
        self::assertSame('facility', $facilityOnlyRight->orderedPdfLogos()['right']['kind'] ?? null);

        $facilityOnlyLeft = new BrandLogoContext(
            facilityLogoUrl: '/facilities/2/logo',
            facilityLogoAlt: 'Logo Kita B',
            facilityLogoDataUri: 'data:image/png;base64,BBB',
            placementOrder: BrandLogoPlacementOrder::FacilityLeft,
        );

        self::assertTrue($facilityOnlyLeft->hasAnyLogo());
        self::assertFalse($facilityOnlyLeft->hasBothLogos());
        self::assertSame('facility', $facilityOnlyLeft->orderedWebLogos()['left']['kind'] ?? null);
        self::assertNull($facilityOnlyLeft->orderedWebLogos()['right']);
        self::assertSame('facility', $facilityOnlyLeft->orderedPdfLogos()['left']['kind'] ?? null);
        self::assertNull($facilityOnlyLeft->orderedPdfLogos()['right']);
    }
}
