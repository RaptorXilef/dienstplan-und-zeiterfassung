<?php

declare(strict_types=1);

namespace App\Tests\Unit\SharedKernel\Domain;

use App\SharedKernel\Domain\TimeOfDay;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TimeOfDayTest extends TestCase
{
    public function testConstructionParsingAndConversions(): void
    {
        $morning = new TimeOfDay(8, 15);
        $afternoon = TimeOfDay::fromString('16:45');
        $fromMinutes = TimeOfDay::fromMinutesSinceMidnight(495);

        self::assertTrue($morning->equals($fromMinutes));
        self::assertSame('08:15', $morning->format());
        self::assertSame('08:15', (string) $morning);
        self::assertSame(495, $morning->toMinutesSinceMidnight());
        self::assertSame(29700, $morning->toSecondsSinceMidnight());
        self::assertSame(510, $morning->differenceTo($afternoon)->value);
        self::assertSame(-510, $afternoon->differenceTo($morning)->value);
        self::assertTrue($morning->isBefore($afternoon));
        self::assertTrue($morning->isBeforeOrEqual($morning));
        self::assertTrue($afternoon->isAfter($morning));
        self::assertTrue($afternoon->isAfterOrEqual($afternoon));
        self::assertSame(-1, $morning->compareTo($afternoon));
    }

    #[DataProvider('provideInvalidTimes')]
    public function testInvalidConstructorBoundsThrowException(int $hour, int $minute): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new TimeOfDay($hour, $minute);
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function provideInvalidTimes(): iterable
    {
        yield 'negative hour' => [-1, 0];
        yield 'hour 24' => [24, 0];
        yield 'negative minute' => [8, -1];
        yield 'minute 60' => [8, 60];
    }

    public function testFromMinutesSinceMidnightOutOfRangeThrowsException(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        TimeOfDay::fromMinutesSinceMidnight(1440);
    }

    public function testFromStringInvalidFormatThrowsException(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        TimeOfDay::fromString('8:5');
    }
}
