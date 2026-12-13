<?php

declare(strict_types=1);

namespace App\Tests\Unit\SharedKernel\Domain;

use App\SharedKernel\Domain\TimeRange;
use PHPUnit\Framework\TestCase;

final class TimeRangeTest extends TestCase
{
    public function testValidTimeRangeDurationAndFormatting(): void
    {
        $range = TimeRange::fromStrings('08:00', '14:30');

        self::assertTrue($range->isValid());
        self::assertFalse($range->isStartEqualToEnd());
        self::assertFalse($range->isEndBeforeStart());
        self::assertSame(390, $range->duration()->value);
        self::assertSame(390, $range->signedDuration()->value);
        self::assertSame('08:00-14:30', $range->format());
        self::assertSame('08:00-14:30', (string) $range);
    }

    public function testStartEqualsEndDetection(): void
    {
        $range = TimeRange::fromStrings('09:00', '09:00');

        self::assertFalse($range->isValid());
        self::assertTrue($range->isStartEqualToEnd());
        self::assertFalse($range->isEndBeforeStart());
        self::assertSame(0, $range->duration()->value);
        self::assertSame(0, $range->signedDuration()->value);
    }

    public function testEndBeforeStartDetection(): void
    {
        $range = TimeRange::fromStrings('14:00', '12:30');

        self::assertFalse($range->isValid());
        self::assertFalse($range->isStartEqualToEnd());
        self::assertTrue($range->isEndBeforeStart());
        self::assertSame(0, $range->duration()->value);
        self::assertSame(-90, $range->signedDuration()->value);
    }

    public function testOverlapAndGapCalculation(): void
    {
        $first = TimeRange::fromStrings('08:00', '11:30');
        $adjacent = TimeRange::fromStrings('11:30', '15:00');
        $withGap = TimeRange::fromStrings('11:45', '15:15');
        $overlapping = TimeRange::fromStrings('11:15', '15:00');

        self::assertFalse($first->overlaps($adjacent));
        self::assertTrue($first->isFollowedWithoutOverlapBy($adjacent));
        self::assertSame(0, $first->gapTo($adjacent)->value);

        self::assertFalse($first->overlaps($withGap));
        self::assertTrue($first->isFollowedWithoutOverlapBy($withGap));
        self::assertSame(15, $first->gapTo($withGap)->value);
        self::assertSame(900, $first->gapSecondsTo($withGap));

        self::assertTrue($first->overlaps($overlapping));
        self::assertFalse($first->isFollowedWithoutOverlapBy($overlapping));
        self::assertSame(-15, $first->gapTo($overlapping)->value);
    }
}
