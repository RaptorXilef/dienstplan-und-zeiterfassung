<?php

declare(strict_types=1);

namespace App\Tests\Unit\TimeTracking;

use App\Contracts\TimeTracking\PlannedShiftForDay;
use App\SharedKernel\Domain\WorkLocation;
use App\TimeTracking\Domain\DayWorkTimelineBuilder;
use App\TimeTracking\Domain\TimeInterval;
use PHPUnit\Framework\TestCase;

final class DayWorkTimelineBuilderTest extends TestCase
{
    public function testBuildsTwoTrackTimelineWithOnSiteRemoteBreakAndLiveNowMarker(): void
    {
        $builder = new DayWorkTimelineBuilder();
        $utc = new \DateTimeZone('UTC');

        $planned = new PlannedShiftForDay(
            date: '2026-06-15',
            block1StartHour: 8,
            block1StartMinute: 0,
            block1EndHour: 16,
            block1EndMinute: 30,
        );

        $segments = [
            new TimeInterval(
                new \DateTimeImmutable('2026-06-15 08:00:00', $utc),
                new \DateTimeImmutable('2026-06-15 12:00:00', $utc),
                WorkLocation::OnSite,
            ),
            new TimeInterval(
                new \DateTimeImmutable('2026-06-15 13:00:00', $utc),
                null,
                WorkLocation::Remote,
            ),
        ];

        $breaks = [
            new TimeInterval(
                new \DateTimeImmutable('2026-06-15 10:00:00', $utc),
                new \DateTimeImmutable('2026-06-15 10:30:00', $utc),
            ),
        ];

        $now = new \DateTimeImmutable('2026-06-15 15:00:00', $utc);

        $view = $builder->build(
            plannedShift: $planned,
            segments: $segments,
            breaks: $breaks,
            now: $now,
        );

        self::assertSame(640, $view->viewBoxWidth);
        self::assertSame(96, $view->viewBoxHeight);
        self::assertSame(360, $view->windowStartMinutes);
        self::assertSame(1080, $view->windowEndMinutes);
        self::assertTrue($view->hasPlannedContent);
        self::assertTrue($view->hasRemoteSegments);
        self::assertTrue($view->hasBreaks);
        self::assertCount(1, $view->plannedBars);
        self::assertSame('tl-bar-planned', $view->plannedBars[0]->cssClass);

        self::assertCount(2, $view->actualBars);
        self::assertSame('tl-bar-actual-onsite', $view->actualBars[0]->cssClass);
        self::assertNull($view->actualBars[0]->inlineLabel);
        self::assertSame('tl-bar-actual-remote', $view->actualBars[1]->cssClass);
        self::assertSame('HO', $view->actualBars[1]->inlineLabel);

        self::assertCount(1, $view->breakBars);
        self::assertSame('tl-bar-break', $view->breakBars[0]->cssClass);

        self::assertNotNull($view->nowLineX);
        self::assertSame('15:00', $view->nowLabel);
        self::assertStringContainsString('08:00-16:30', $view->plannedSummaryText);
        self::assertStringContainsString('(HO)', $view->actualSummaryText);
    }

    public function testExpandsAxisDynamicallyForEarlyAndLateSegments(): void
    {
        $builder = new DayWorkTimelineBuilder();
        $utc = new \DateTimeZone('UTC');

        $segments = [
            new TimeInterval(
                new \DateTimeImmutable('2026-06-15 05:15:00', $utc),
                new \DateTimeImmutable('2026-06-15 20:30:00', $utc),
                WorkLocation::OnSite,
            ),
        ];

        $view = $builder->build(
            plannedShift: null,
            segments: $segments,
            breaks: [],
        );

        self::assertSame(300, $view->windowStartMinutes); // 05:00
        self::assertSame(1260, $view->windowEndMinutes); // 21:00
        self::assertFalse($view->hasPlannedContent);
        self::assertSame('Kein fester Plan', $view->plannedSummaryText);
        self::assertNull($view->nowLineX);
        self::assertSame('05:00', $view->ticks[0]->label);
        self::assertSame('21:00', $view->ticks[count($view->ticks) - 1]->label);
    }

    public function testRendersFlextimeTargetProgressBarAndCompactKioskDimensions(): void
    {
        $builder = new DayWorkTimelineBuilder();
        $utc = new \DateTimeZone('UTC');

        $segments = [
            new TimeInterval(
                new \DateTimeImmutable('2026-06-15 08:00:00', $utc),
                new \DateTimeImmutable('2026-06-15 13:30:00', $utc),
                WorkLocation::Remote,
            ),
        ];

        $view = $builder->build(
            plannedShift: null,
            segments: $segments,
            breaks: [],
            isFlextimeDay: true,
            flextimeDailyTargetNetMinutes: 480,
            flextimeLabel: 'Homeoffice',
            creditedNetMinutes: 330,
            compact: true,
        );

        self::assertSame(84, $view->viewBoxHeight);
        self::assertTrue($view->isFlextimeDay);
        self::assertTrue($view->hasPlannedContent);
        self::assertCount(2, $view->plannedBars);
        self::assertSame('tl-bar-flex-target', $view->plannedBars[0]->cssClass);
        self::assertSame('tl-bar-flex-progress', $view->plannedBars[1]->cssClass);
        self::assertGreaterThan(0.0, $view->plannedBars[1]->width);
        self::assertLessThan($view->plannedBars[0]->width, $view->plannedBars[1]->width);
        self::assertStringContainsString('08:00 h - 05:30 h erreicht', $view->plannedSummaryText);
    }
}
