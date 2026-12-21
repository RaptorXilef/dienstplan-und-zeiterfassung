<?php

declare(strict_types=1);

namespace App\TimeTracking\Domain;

use App\Contracts\TimeTracking\PlannedShiftForDay;
use App\SharedKernel\Domain\Timeline\DayWorkTimelineBuilder as SharedDayWorkTimelineBuilder;
use App\SharedKernel\Domain\Timeline\DayWorkTimelineView as SharedDayWorkTimelineView;
use App\SharedKernel\Domain\Timeline\TimelineBlock;
use App\SharedKernel\Domain\Timeline\TimelineSegment;

final readonly class DayWorkTimelineBuilder
{
    public const int DEFAULT_START_MINUTES = SharedDayWorkTimelineBuilder::DEFAULT_START_MINUTES;
    public const int DEFAULT_END_MINUTES = SharedDayWorkTimelineBuilder::DEFAULT_END_MINUTES;
    public const int VIEWBOX_WIDTH = SharedDayWorkTimelineBuilder::VIEWBOX_WIDTH;
    public const float TRACK_START_X = SharedDayWorkTimelineBuilder::TRACK_START_X;
    public const float TRACK_END_X = SharedDayWorkTimelineBuilder::TRACK_END_X;
    public const float TRACK_WIDTH = SharedDayWorkTimelineBuilder::TRACK_WIDTH;
    public const float MIN_BAR_WIDTH = SharedDayWorkTimelineBuilder::MIN_BAR_WIDTH;

    public function __construct(
        private SharedDayWorkTimelineBuilder $sharedBuilder = new SharedDayWorkTimelineBuilder(),
    ) {
    }

    /**
     * @param list<TimeInterval> $segments
     * @param list<TimeInterval> $breaks
     */
    public function build(
        ?PlannedShiftForDay $plannedShift,
        array $segments,
        array $breaks,
        ?\DateTimeImmutable $now = null,
        bool $isFlextimeDay = false,
        ?int $flextimeDailyTargetNetMinutes = null,
        ?string $flextimeLabel = null,
        int $creditedNetMinutes = 0,
        bool $compact = false,
    ): SharedDayWorkTimelineView {
        $plannedBlocks = [];
        if (!$isFlextimeDay && $plannedShift !== null) {
            $b1Start = ($plannedShift->block1StartHour * 60) + $plannedShift->block1StartMinute;
            $b1End = ($plannedShift->block1EndHour * 60) + $plannedShift->block1EndMinute;
            if ($b1End > $b1Start) {
                $plannedBlocks[] = new TimelineBlock(
                    startMinutes: $b1Start,
                    endMinutes: $b1End,
                    label: sprintf(
                        'Geplanter Dienst %02d:%02d-%02d:%02d',
                        $plannedShift->block1StartHour,
                        $plannedShift->block1StartMinute,
                        $plannedShift->block1EndHour,
                        $plannedShift->block1EndMinute,
                    ),
                );
            }
            if (
                $plannedShift->block2StartHour !== null
                && $plannedShift->block2StartMinute !== null
                && $plannedShift->block2EndHour !== null
                && $plannedShift->block2EndMinute !== null
            ) {
                $b2Start = ($plannedShift->block2StartHour * 60) + $plannedShift->block2StartMinute;
                $b2End = ($plannedShift->block2EndHour * 60) + $plannedShift->block2EndMinute;
                if ($b2End > $b2Start) {
                    $plannedBlocks[] = new TimelineBlock(
                        startMinutes: $b2Start,
                        endMinutes: $b2End,
                        label: sprintf(
                            'Geplanter Dienst Block 2 %02d:%02d-%02d:%02d',
                            $plannedShift->block2StartHour,
                            $plannedShift->block2StartMinute,
                            $plannedShift->block2EndHour,
                            $plannedShift->block2EndMinute,
                        ),
                    );
                }
            }
        }

        $timelineSegments = [];
        foreach ($segments as $segment) {
            $timelineSegments[] = new TimelineSegment(
                startMinutes: $this->minutesOfDay($segment->startAt),
                endMinutes: $segment->endAt !== null ? $this->minutesOfDay($segment->endAt) : null,
                workLocation: $segment->workLocation,
                startLabel: $segment->startAt->format('H:i'),
                endLabel: $segment->endAt?->format('H:i'),
            );
        }

        $timelineBreaks = [];
        foreach ($breaks as $breakInterval) {
            $timelineBreaks[] = new TimelineSegment(
                startMinutes: $this->minutesOfDay($breakInterval->startAt),
                endMinutes: $breakInterval->endAt !== null ? $this->minutesOfDay($breakInterval->endAt) : null,
                startLabel: $breakInterval->startAt->format('H:i'),
                endLabel: $breakInterval->endAt?->format('H:i'),
            );
        }

        return $this->sharedBuilder->build(
            plannedBlocks: $plannedBlocks,
            segments: $timelineSegments,
            breaks: $timelineBreaks,
            now: $now,
            isFlextimeDay: $isFlextimeDay,
            flextimeDailyTargetNetMinutes: $flextimeDailyTargetNetMinutes,
            flextimeLabel: $flextimeLabel,
            creditedNetMinutes: $creditedNetMinutes,
            compact: $compact,
            plannedSummaryOverride: $plannedShift !== null ? 'Soll: '.$plannedShift->formatSummary() : null,
        );
    }

    private function minutesOfDay(\DateTimeImmutable $dateTime): int
    {
        return ((int) $dateTime->format('H')) * 60 + ((int) $dateTime->format('i'));
    }
}
