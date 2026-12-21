<?php

declare(strict_types=1);

namespace App\SharedKernel\Domain\Timeline;

final readonly class DayWorkTimelineView
{
    /**
     * @param list<TimelineTick> $ticks
     * @param list<TimelineBar>  $plannedBars
     * @param list<TimelineBar>  $actualBars
     * @param list<TimelineBar>  $breakBars
     */
    public function __construct(
        public int $viewBoxWidth,
        public int $viewBoxHeight,
        public float $trackStartX,
        public float $trackWidth,
        public float $plannedTrackY,
        public float $actualTrackY,
        public float $trackHeight,
        public float $axisY,
        public int $windowStartMinutes,
        public int $windowEndMinutes,
        public array $ticks,
        public array $plannedBars,
        public array $actualBars,
        public array $breakBars,
        public ?float $nowLineX,
        public ?string $nowLabel,
        public bool $isFlextimeDay,
        public bool $hasRemoteSegments,
        public bool $hasBreaks,
        public bool $hasPlannedContent,
        public string $plannedSummaryText,
        public string $actualSummaryText,
        public string $accessibleSummary,
    ) {
    }
}
