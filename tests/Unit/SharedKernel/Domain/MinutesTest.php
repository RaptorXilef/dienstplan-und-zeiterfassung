<?php

declare(strict_types=1);

namespace App\Tests\Unit\SharedKernel\Domain;

use App\SharedKernel\Domain\Minutes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MinutesTest extends TestCase
{
    #[DataProvider('provideDecimalHoursConversions')]
    public function testFromDecimalHoursAndToDecimalHours(float $decimalHours, int $expectedMinutes, float $expectedRoundedHours): void
    {
        $minutes = Minutes::fromDecimalHours($decimalHours);

        self::assertSame($expectedMinutes, $minutes->value);
        self::assertSame($expectedMinutes, $minutes->toInt());
        self::assertSame($expectedMinutes * 60, $minutes->toSeconds());
        self::assertSame($expectedRoundedHours, $minutes->toDecimalHours(2));
    }

    /**
     * @return iterable<string, array{float, int, float}>
     */
    public static function provideDecimalHoursConversions(): iterable
    {
        yield 'zero' => [0.0, 0, 0.0];
        yield 'half hour' => [0.5, 30, 0.5];
        yield 'quarter hour' => [0.25, 15, 0.25];
        yield 'standard full day' => [8.0, 480, 8.0];
        yield 'contract 39.4 hours' => [39.4, 2364, 39.4];
        yield 'negative balance' => [-1.75, -105, -1.75];
        yield 'rounded repeating third' => [1.0 / 3.0, 20, 0.33];
    }

    #[DataProvider('provideFormattedDurations')]
    public function testFormatAndFromFormatted(int $rawMinutes, string $expectedFormat, string $expectedSigned): void
    {
        $minutes = Minutes::fromInt($rawMinutes);

        self::assertSame($expectedFormat, $minutes->format());
        self::assertSame($expectedFormat, (string) $minutes);
        self::assertSame($expectedSigned, $minutes->formatSigned());
        self::assertTrue($minutes->equals(Minutes::fromFormatted($expectedFormat)));
        self::assertTrue($minutes->equals(Minutes::fromFormatted($expectedSigned)));
    }

    /**
     * @return iterable<string, array{int, string, string}>
     */
    public static function provideFormattedDurations(): iterable
    {
        yield 'zero' => [0, '00:00', '00:00'];
        yield 'forty five minutes' => [45, '00:45', '+00:45'];
        yield 'six hours thirty' => [390, '06:30', '+06:30'];
        yield 'negative one hour thirty' => [-90, '-01:30', '-01:30'];
        yield 'over hundred hours' => [6005, '100:05', '+100:05'];
    }

    public function testArithmeticAndComparisons(): void
    {
        $a = Minutes::fromHoursAndMinutes(6, 30);
        $b = Minutes::fromHours(2);

        self::assertSame(510, $a->add($b)->value);
        self::assertSame(270, $a->subtract($b)->value);
        self::assertSame(195, $a->multiply(0.5)->value);
        self::assertSame(-390, $a->negate()->value);
        self::assertSame(390, $a->negate()->abs()->value);
        self::assertSame(390, $a->max($b)->value);
        self::assertSame(120, $a->min($b)->value);
        self::assertTrue($a->isPositive());
        self::assertTrue($a->negate()->isNegative());
        self::assertTrue(Minutes::zero()->isZero());
        self::assertTrue($a->isGreaterThan($b));
        self::assertTrue($a->isGreaterThanOrEqual($a));
        self::assertTrue($b->isLessThan($a));
        self::assertTrue($b->isLessThanOrEqual($b));
        self::assertSame(1, $a->compareTo($b));
        self::assertSame(-1, $b->compareTo($a));
        self::assertSame(0, $a->compareTo(new Minutes(390)));
    }

    public function testFromHoursAndMinutesRejectsNegativeValues(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Minutes::fromHoursAndMinutes(-1, 30);
    }

    public function testFromFormattedRejectsInvalidFormat(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Minutes::fromFormatted('08:60');
    }

    public function testFromDecimalHoursRejectsNonFinite(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Minutes::fromDecimalHours(\INF);
    }
}
