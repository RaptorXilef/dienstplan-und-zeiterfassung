<?php

declare(strict_types=1);

namespace App\TimeTracking\Domain;

use App\Contracts\TimeTracking\PlannedShiftForDay;
use App\SharedKernel\Domain\Minutes;

final readonly class DayWorkTimelineBuilder
{
    public const int DEFAULT_START_MINUTES = 360; // 06:00
    public const int DEFAULT_END_MINUTES = 1080; // 18:00
    public const int VIEWBOX_WIDTH = 640;
    public const float TRACK_START_X = 52.0;
    public const float TRACK_END_X = 624.0;
    public const float TRACK_WIDTH = 572.0;
    public const float MIN_BAR_WIDTH = 4.0;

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
    ): DayWorkTimelineView {
        $viewBoxHeight = $compact ? 84 : 96;
        $plannedTrackY = $compact ? 10.0 : 12.0;
        $actualTrackY = $compact ? 36.0 : 44.0;
        $trackHeight = $compact ? 18.0 : 22.0;
        $axisY = $compact ? 72.0 : 84.0;

        /** @var list<array{start: int, end: int, label: string}> $plannedBlocks */
        $plannedBlocks = [];
        if (!$isFlextimeDay && $plannedShift !== null) {
            $b1Start = $plannedShift->block1StartHour * 60 + $plannedShift->block1StartMinute;
            $b1End = $plannedShift->block1EndHour * 60 + $plannedShift->block1EndMinute;
            if ($b1End > $b1Start) {
                $plannedBlocks[] = [
                    'start' => $b1Start,
                    'end' => $b1End,
                    'label' => sprintf(
                        'Geplanter Dienst %02d:%02d-%02d:%02d',
                        $plannedShift->block1StartHour,
                        $plannedShift->block1StartMinute,
                        $plannedShift->block1EndHour,
                        $plannedShift->block1EndMinute,
                    ),
                ];
            }
            if (
                $plannedShift->block2StartHour !== null
                && $plannedShift->block2StartMinute !== null
                && $plannedShift->block2EndHour !== null
                && $plannedShift->block2EndMinute !== null
            ) {
                $b2Start = $plannedShift->block2StartHour * 60 + $plannedShift->block2StartMinute;
                $b2End = $plannedShift->block2EndHour * 60 + $plannedShift->block2EndMinute;
                if ($b2End > $b2Start) {
                    $plannedBlocks[] = [
                        'start' => $b2Start,
                        'end' => $b2End,
                        'label' => sprintf(
                            'Geplanter Dienst Block 2 %02d:%02d-%02d:%02d',
                            $plannedShift->block2StartHour,
                            $plannedShift->block2StartMinute,
                            $plannedShift->block2EndHour,
                            $plannedShift->block2EndMinute,
                        ),
                    ];
                }
            }
        }

        $hasOpenInterval = false;
        foreach ($segments as $segment) {
            if ($segment->isOpen()) {
                $hasOpenInterval = true;
                break;
            }
        }
        if (!$hasOpenInterval) {
            foreach ($breaks as $breakInterval) {
                if ($breakInterval->isOpen()) {
                    $hasOpenInterval = true;
                    break;
                }
            }
        }

        $nowMinutes = $now !== null ? $this->minutesOfDay($now) : null;

        $minMinute = self::DEFAULT_START_MINUTES;
        $maxMinute = self::DEFAULT_END_MINUTES;

        foreach ($plannedBlocks as $block) {
            $minMinute = min($minMinute, $block['start']);
            $maxMinute = max($maxMinute, $block['end']);
        }

        foreach ($segments as $segment) {
            $sMin = $this->minutesOfDay($segment->startAt);
            $eMin = $segment->endAt !== null
                ? $this->minutesOfDay($segment->endAt)
                : ($nowMinutes !== null ? max($sMin + 1, $nowMinutes) : min(1440, $sMin + 5));
            $minMinute = min($minMinute, $sMin);
            $maxMinute = max($maxMinute, $eMin);
        }

        foreach ($breaks as $breakInterval) {
            $sMin = $this->minutesOfDay($breakInterval->startAt);
            $eMin = $breakInterval->endAt !== null
                ? $this->minutesOfDay($breakInterval->endAt)
                : ($nowMinutes !== null ? max($sMin + 1, $nowMinutes) : min(1440, $sMin + 5));
            $minMinute = min($minMinute, $sMin);
            $maxMinute = max($maxMinute, $eMin);
        }

        if ($hasOpenInterval && $nowMinutes !== null) {
            $minMinute = min($minMinute, $nowMinutes);
            $maxMinute = max($maxMinute, $nowMinutes);
        }

        $windowStart = min(self::DEFAULT_START_MINUTES, max(0, intdiv($minMinute, 60) * 60));
        $ceilEnd = (int) (ceil($maxMinute / 60) * 60);
        $windowEnd = max(self::DEFAULT_END_MINUTES, min(1440, $ceilEnd));
        $labelStep = 120;

        $ticks = [];
        for ($m = $windowStart; $m <= $windowEnd; $m += 60) {
            $x = $this->mapMinutesToX($m, $windowStart, $windowEnd);
            $hours = intdiv($m, 60);
            $ticks[] = new TimelineTick(
                x: $x,
                label: sprintf('%02d:00', $hours),
                showLabel: (($m - $windowStart) % $labelStep) === 0 || $m === $windowEnd,
            );
        }

        $plannedBars = [];
        $hasPlannedContent = false;
        if ($isFlextimeDay) {
            $hasPlannedContent = true;
            $targetMinutes = max(0, $flextimeDailyTargetNetMinutes ?? 0);
            $safeCredited = max(0, $creditedNetMinutes);
            $labelSuffix = ($flextimeLabel !== null && trim($flextimeLabel) !== '') ? ' - '.trim($flextimeLabel) : '';
            $plannedSummaryText = sprintf(
                'Soll (Gleitzeit%s): %s h - %s h erreicht',
                $labelSuffix,
                Minutes::fromInt($targetMinutes)->format(),
                Minutes::fromInt($safeCredited)->format(),
            );

            $plannedBars[] = new TimelineBar(
                x: self::TRACK_START_X,
                y: $plannedTrackY,
                width: self::TRACK_WIDTH,
                height: $trackHeight,
                cssClass: 'tl-bar-flex-target',
                ariaTitle: $plannedSummaryText,
            );

            if ($targetMinutes > 0 && $safeCredited > 0) {
                $ratio = min(1.0, $safeCredited / $targetMinutes);
                $progressWidth = round(max(self::MIN_BAR_WIDTH, self::TRACK_WIDTH * $ratio), 2);
                $plannedBars[] = new TimelineBar(
                    x: self::TRACK_START_X,
                    y: $plannedTrackY,
                    width: min(self::TRACK_WIDTH, $progressWidth),
                    height: $trackHeight,
                    cssClass: 'tl-bar-flex-progress',
                    ariaTitle: sprintf('Fortschritt: %d %% des Gleitzeit-Tagessolls', (int) round($ratio * 100)),
                );
            }
        } elseif ($plannedBlocks !== []) {
            $hasPlannedContent = true;
            foreach ($plannedBlocks as $block) {
                $x1 = $this->mapMinutesToX($block['start'], $windowStart, $windowEnd);
                $x2 = $this->mapMinutesToX($block['end'], $windowStart, $windowEnd);
                $plannedBars[] = new TimelineBar(
                    x: $x1,
                    y: $plannedTrackY,
                    width: round(max(self::MIN_BAR_WIDTH, $x2 - $x1), 2),
                    height: $trackHeight,
                    cssClass: 'tl-bar-planned',
                    ariaTitle: $block['label'],
                );
            }
            $plannedSummaryText = 'Soll: '.($plannedShift?->formatSummary() ?? '');
        } else {
            $plannedSummaryText = 'Kein fester Plan';
        }

        $actualBars = [];
        $hasRemoteSegments = false;
        $actualSummaryParts = [];
        foreach ($segments as $segment) {
            $sMin = $this->minutesOfDay($segment->startAt);
            $eMin = $segment->endAt !== null
                ? $this->minutesOfDay($segment->endAt)
                : ($nowMinutes !== null ? max($sMin + 1, $nowMinutes) : min(1440, $sMin + 5));
            $x1 = $this->mapMinutesToX($sMin, $windowStart, $windowEnd);
            $x2 = $this->mapMinutesToX($eMin, $windowStart, $windowEnd);
            $width = round(max(self::MIN_BAR_WIDTH, $x2 - $x1), 2);

            $isRemote = $segment->workLocation->isRemote();
            if ($isRemote) {
                $hasRemoteSegments = true;
            }

            $endLabel = $segment->endAt !== null ? $segment->endAt->format('H:i') : 'laufend';
            $rangeText = $segment->startAt->format('H:i').'-'.$endLabel;
            $actualSummaryParts[] = sprintf('%s (%s)', $rangeText, $segment->workLocation->shortLabel());

            $inlineLabel = ($isRemote && $width >= 26.0) ? 'HO' : null;
            $actualBars[] = new TimelineBar(
                x: $x1,
                y: $actualTrackY,
                width: $width,
                height: $trackHeight,
                cssClass: $isRemote ? 'tl-bar-actual-remote' : 'tl-bar-actual-onsite',
                ariaTitle: sprintf('Ist %s (%s)', $rangeText, $segment->workLocation->label()),
                inlineLabel: $inlineLabel,
                labelX: $inlineLabel !== null ? round($x1 + ($width / 2.0), 2) : null,
                labelY: $inlineLabel !== null ? round($actualTrackY + ($trackHeight / 2.0) + 3.5, 2) : null,
            );
        }

        $actualSummaryText = $actualSummaryParts !== []
            ? 'Ist: '.implode(', ', $actualSummaryParts)
            : 'Noch keine Stempelung';

        $breakBars = [];
        $breakInset = $compact ? 3.0 : 4.0;
        $breakHeight = max(8.0, $trackHeight - ($breakInset * 2.0));
        foreach ($breaks as $breakInterval) {
            $sMin = $this->minutesOfDay($breakInterval->startAt);
            $eMin = $breakInterval->endAt !== null
                ? $this->minutesOfDay($breakInterval->endAt)
                : ($nowMinutes !== null ? max($sMin + 1, $nowMinutes) : min(1440, $sMin + 5));
            $x1 = $this->mapMinutesToX($sMin, $windowStart, $windowEnd);
            $x2 = $this->mapMinutesToX($eMin, $windowStart, $windowEnd);
            $width = round(max(self::MIN_BAR_WIDTH, $x2 - $x1), 2);
            $endLabel = $breakInterval->endAt !== null ? $breakInterval->endAt->format('H:i') : 'laufend';

            $breakBars[] = new TimelineBar(
                x: $x1,
                y: round($actualTrackY + $breakInset, 2),
                width: $width,
                height: round($breakHeight, 2),
                cssClass: 'tl-bar-break',
                ariaTitle: sprintf('Pause %s-%s', $breakInterval->startAt->format('H:i'), $endLabel),
            );
        }

        $nowLineX = ($hasOpenInterval && $nowMinutes !== null)
            ? $this->mapMinutesToX($nowMinutes, $windowStart, $windowEnd)
            : null;
        $nowLabel = ($hasOpenInterval && $now !== null) ? $now->format('H:i') : null;

        $accessibleSummary = sprintf(
            'Tagesverlauf (%02d:00 bis %02d:00 Uhr). %s. %s.',
            intdiv($windowStart, 60),
            intdiv($windowEnd, 60),
            $plannedSummaryText,
            $actualSummaryText,
        );

        return new DayWorkTimelineView(
            viewBoxWidth: self::VIEWBOX_WIDTH,
            viewBoxHeight: $viewBoxHeight,
            trackStartX: self::TRACK_START_X,
            trackWidth: self::TRACK_WIDTH,
            plannedTrackY: $plannedTrackY,
            actualTrackY: $actualTrackY,
            trackHeight: $trackHeight,
            axisY: $axisY,
            windowStartMinutes: $windowStart,
            windowEndMinutes: $windowEnd,
            ticks: $ticks,
            plannedBars: $plannedBars,
            actualBars: $actualBars,
            breakBars: $breakBars,
            nowLineX: $nowLineX,
            nowLabel: $nowLabel,
            isFlextimeDay: $isFlextimeDay,
            hasRemoteSegments: $hasRemoteSegments,
            hasBreaks: $breakBars !== [],
            hasPlannedContent: $hasPlannedContent,
            plannedSummaryText: $plannedSummaryText,
            actualSummaryText: $actualSummaryText,
            accessibleSummary: $accessibleSummary,
        );
    }

    private function minutesOfDay(\DateTimeImmutable $dateTime): int
    {
        return ((int) $dateTime->format('H')) * 60 + ((int) $dateTime->format('i'));
    }

    private function mapMinutesToX(int $minutes, int $windowStart, int $windowEnd): float
    {
        $clamped = max($windowStart, min($windowEnd, $minutes));
        $ratio = ($clamped - $windowStart) / max(1, $windowEnd - $windowStart);

        return round(self::TRACK_START_X + ($ratio * self::TRACK_WIDTH), 2);
    }
}
