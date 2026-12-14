<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity;

use App\Identity\Domain\FictionalLoginEmailBuilder;
use PHPUnit\Framework\TestCase;

final class FictionalLoginEmailBuilderTest extends TestCase
{
    public function testBuildsNormalizedFictionalEmail(): void
    {
        $builder = new FictionalLoginEmailBuilder();

        self::assertSame('1234@jus.de', $builder->build('1234', 'jus', 'de'));
        self::assertSame('ma-007@traeger-nord.org', $builder->build('  MA-007  ', ' TRAEGER-NORD ', '.ORG'));
        self::assertSame('42.1@jus.de', $builder->build(' 42 . 1 ', 'JUS', ''));
    }

    public function testRejectsEmptyPersonnelNumber(): void
    {
        $builder = new FictionalLoginEmailBuilder();

        $this->expectException(\InvalidArgumentException::class);
        $builder->build('   ', 'jus', 'de');
    }

    public function testRejectsInvalidCarrierShortCode(): void
    {
        $builder = new FictionalLoginEmailBuilder();

        $this->expectException(\InvalidArgumentException::class);
        $builder->build('1234', 'a', 'de');
    }

    public function testRejectsInvalidDomainSuffix(): void
    {
        $builder = new FictionalLoginEmailBuilder();

        $this->expectException(\InvalidArgumentException::class);
        $builder->build('1234', 'jus', '123');
    }
}
