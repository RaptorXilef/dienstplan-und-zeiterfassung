<?php

declare(strict_types=1);

namespace App\Tests\Unit\SharedKernel\Domain;

use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\UserId;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class UuidValueObjectTest extends TestCase
{
    public function testValidUuidIsNormalizedToLowercase(): void
    {
        $id = FacilityId::fromString('  0194A3B2-C4D5-7E8F-9A0B-1C2D3E4F5A6B  ');

        self::assertSame('0194a3b2-c4d5-7e8f-9a0b-1c2d3e4f5a6b', $id->toString());
        self::assertSame('0194a3b2-c4d5-7e8f-9a0b-1c2d3e4f5a6b', (string) $id);
    }

    public function testEqualityChecksTypeAndValue(): void
    {
        $uuid = '0194a3b2-c4d5-7e8f-9a0b-1c2d3e4f5a6b';
        $otherUuid = '0194a3b2-c4d5-7e8f-9a0b-1c2d3e4f5a6c';

        $facilityIdA = FacilityId::fromString($uuid);
        $facilityIdB = FacilityId::fromString(strtoupper($uuid));
        $facilityIdC = FacilityId::fromString($otherUuid);
        $userId = UserId::fromString($uuid);
        $areaId = AreaId::fromString($uuid);
        $staffId = StaffId::fromString($uuid);

        self::assertTrue($facilityIdA->equals($facilityIdB));
        self::assertFalse($facilityIdA->equals($facilityIdC));
        self::assertFalse($facilityIdA->equals($userId));
        self::assertFalse($facilityIdA->equals($areaId));
        self::assertFalse($facilityIdA->equals($staffId));
    }

    #[DataProvider('provideInvalidUuids')]
    public function testInvalidUuidThrowsException(string $invalid): void
    {
        $this->expectException(\InvalidArgumentException::class);

        FacilityId::fromString($invalid);
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function provideInvalidUuids(): iterable
    {
        yield 'empty' => [''];
        yield 'whitespace' => ['   '];
        yield 'too short' => ['0194a3b2-c4d5-7e8f-9a0b-1c2d3e4f5a6'];
        yield 'missing hyphens' => ['0194a3b2c4d57e8f9a0b1c2d3e4f5a6b'];
        yield 'non-hex characters' => ['0194a3b2-c4d5-7e8f-9a0b-1c2d3e4f5a6z'];
        yield 'plain text' => ['not-a-uuid'];
    }
}
