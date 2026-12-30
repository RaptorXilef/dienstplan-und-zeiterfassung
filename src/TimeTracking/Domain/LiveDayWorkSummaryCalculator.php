<?php

declare(strict_types=1);

namespace App\TimeTracking\Domain;

use App\Contracts\TimeTracking\PlannedShiftForDay;
use App\SharedKernel\Domain\TimeOfDay;
use App\SharedKernel\Domain\TimeRange;
use App\ShiftPlanning\Domain\BreakCalculationMode;
use App\ShiftPlanning\Domain\BreakCalculator;

final readonly class LiveDayWorkSummaryCalculator
{
    public const string NO_PLANNED_SHIFT_LABEL = 'Kein Dienst geplant';

    public function __construct(
        private TrackedWorkTimeCalculator $trackedWorkTimeCalculator = new TrackedWorkTimeCalculator(),
        private BreakCalculator $breakCalculator = new BreakCalculator(),
    ) {
    }

    public function calculate(
        PunchState $state,
        \DateTimeImmutable $now,
        bool $isMinor,
        BreakCalculationMode $breakMode,
        int $breakGracePeriodMinutes = 0,
        ?PlannedShiftForDay $plannedShift = null,
        bool $spontaneousOvertimeWithoutBreak = false,
        ?string $spontaneousOvertimeReason = null,
        ?int $overrideStampedBreakMinutes = null,
        ?PunchState $physicalState = null,
        bool $isFlextimeDay = false,
        ?int $flextimeDailyTargetNetMinutes = null,
        ?string $flextimeLabel = null,
        bool $isTimeOnlyProfile = false,
        ?int $contractDailyTargetNetMinutes = null,
        ?ClockTargetSource $targetSource = null,
        ?string $targetSourceNote = null,
    ): LiveDayWorkSummary {
        [$plannedWindowLabel, $plannedTargetNetMinutes, $plannedGrossMinutes, $resolvedTargetSource, $resolvedTargetSourceNote] = $this->resolvePlannedShiftMetrics(
            $plannedShift,
            $isMinor,
            $breakMode,
            $isFlextimeDay,
            $flextimeDailyTargetNetMinutes,
            $flextimeLabel,
            $isTimeOnlyProfile,
            $contractDailyTargetNetMinutes,
            $targetSource,
            $targetSourceNote,
        );

        $isLiveProjection = $state->status === PunchSessionStatus::Working
            || $state->status === PunchSessionStatus::OnBreak;

        $snapshotSegments = [];
        $openSegmentRemainderSeconds = 0;
        foreach ($state->segments as $segment) {
            if ($segment->isOpen()) {
                $closeAt = $now >= $segment->startAt ? $now : $segment->startAt;
                $elapsedSeconds = max(0, $closeAt->getTimestamp() - $segment->startAt->getTimestamp());
                $openSegmentRemainderSeconds = $elapsedSeconds % 60;
                $snapshotSegments[] = $segment->close($closeAt);
            } else {
                $snapshotSegments[] = $segment;
            }
        }

        $snapshotBreaks = [];
        $openBreakRemainderSeconds = 0;
        foreach ($state->breaks as $breakInterval) {
            if ($breakInterval->isOpen()) {
                $closeAt = $now >= $breakInterval->startAt ? $now : $breakInterval->startAt;
                $elapsedSeconds = max(0, $closeAt->getTimestamp() - $breakInterval->startAt->getTimestamp());
                $openBreakRemainderSeconds = $elapsedSeconds % 60;
                $snapshotBreaks[] = $breakInterval->close($closeAt);
            } else {
                $snapshotBreaks[] = $breakInterval;
            }
        }

        $effectiveOverrideBreak = ($snapshotBreaks === [] && $overrideStampedBreakMinutes !== null && $overrideStampedBreakMinutes > 0)
            ? $overrideStampedBreakMinutes
            : null;

        $tracked = $this->trackedWorkTimeCalculator->calculate(
            segments: $snapshotSegments,
            breaks: $snapshotBreaks,
            isMinor: $isMinor,
            breakMode: $breakMode,
            overrideStampedBreakMinutes: $effectiveOverrideBreak,
            breakGracePeriodMinutes: $breakGracePeriodMinutes,
            spontaneousOvertimeWithoutBreak: $spontaneousOvertimeWithoutBreak,
            spontaneousOvertimeReason: $spontaneousOvertimeReason,
            plannedGrossMinutes: $plannedGrossMinutes,
        );

        $presenceGrossMinutes = $tracked->grossMinutes->toInt();
        $stampedBreakMinutes = $tracked->rawStampedBreakMinutes->toInt();
        $effectiveBreakMinutes = $tracked->effectiveBreakMinutes->toInt();
        $creditedNetMinutes = max(0, $presenceGrossMinutes - $effectiveBreakMinutes);
        $overtimeDeltaMinutes = $creditedNetMinutes - $plannedTargetNetMinutes;

        $effectivePhysicalState = $physicalState ?? $state;
        $physicalFirstCheckIn = $effectivePhysicalState->segments[0]->startAt ?? null;
        $billingFirstStart = $state->segments[0]->startAt ?? null;
        $physicalLastSegment = $effectivePhysicalState->segments !== []
            ? $effectivePhysicalState->segments[count($effectivePhysicalState->segments) - 1]
            : null;
        $billingLastSegment = $state->segments !== []
            ? $state->segments[count($state->segments) - 1]
            : null;

        $showEarlyArrivalDeficitHint = $physicalFirstCheckIn !== null
            && $billingFirstStart !== null
            && $physicalFirstCheckIn < $billingFirstStart
            && $overtimeDeltaMinutes < 0;

        return new LiveDayWorkSummary(
            plannedWindowLabel: $plannedWindowLabel,
            plannedTargetNetMinutes: $plannedTargetNetMinutes,
            presenceGrossMinutes: $presenceGrossMinutes,
            stampedBreakMinutes: $stampedBreakMinutes,
            effectiveBreakMinutes: $effectiveBreakMinutes,
            creditedNetMinutes: $creditedNetMinutes,
            overtimeDeltaMinutes: $overtimeDeltaMinutes,
            isLiveProjection: $isLiveProjection,
            statutoryBreakMinutes: $tracked->statutoryBreakMinutes->toInt(),
            statutoryBreakTopUpMinutes: $tracked->statutoryBreakTopUpMinutes->toInt(),
            appliedBreakGraceMinutes: $tracked->appliedBreakGraceMinutes->toInt(),
            presenceSubminuteSeconds: $openSegmentRemainderSeconds,
            breakSubminuteSeconds: $openBreakRemainderSeconds,
            physicalCheckInLabel: $physicalFirstCheckIn?->format('H:i'),
            billingStartLabel: $billingFirstStart?->format('H:i'),
            physicalCheckOutLabel: $physicalLastSegment?->endAt?->format('H:i'),
            billingEndLabel: $billingLastSegment?->endAt?->format('H:i'),
            showEarlyArrivalDeficitHint: $showEarlyArrivalDeficitHint,
            targetSource: $resolvedTargetSource,
            targetSourceNote: $resolvedTargetSourceNote,
        );
    }

    /**
     * @return array{0: string, 1: int, 2: ?int, 3: ClockTargetSource, 4: ?string}
     */
    private function resolvePlannedShiftMetrics(
        ?PlannedShiftForDay $plannedShift,
        bool $isMinor,
        BreakCalculationMode $breakMode,
        bool $isFlextimeDay = false,
        ?int $flextimeDailyTargetNetMinutes = null,
        ?string $flextimeLabel = null,
        bool $isTimeOnlyProfile = false,
        ?int $contractDailyTargetNetMinutes = null,
        ?ClockTargetSource $targetSource = null,
        ?string $targetSourceNote = null,
    ): array {
        if ($plannedShift === null) {
            if ($isFlextimeDay) {
                $targetMinutes = max(0, $flextimeDailyTargetNetMinutes ?? 0);
                $formattedTarget = sprintf('%02d:%02d', intdiv($targetMinutes, 60), $targetMinutes % 60);
                $trimmedLabel = $flextimeLabel !== null ? trim($flextimeLabel) : '';
                $label = ($trimmedLabel !== '' && mb_strtolower($trimmedLabel) !== 'gleitzeit')
                    ? sprintf('Gleitzeit - %s (Soll: %s)', $trimmedLabel, $formattedTarget)
                    : sprintf('Tages-Soll (Gleitzeit): %s', $formattedTarget);

                return [$label, $targetMinutes, null, ClockTargetSource::Flextime, $targetSourceNote];
            }

            if ($targetSource === ClockTargetSource::ExtraDayOvertime) {
                return [
                    'Kein Soll (Zusatztag)',
                    0,
                    null,
                    ClockTargetSource::ExtraDayOvertime,
                    $targetSourceNote ?? ContractualClockTargetResolver::NOTE_EXTRA_DAY_OVERTIME,
                ];
            }

            if (
                ($targetSource === ClockTargetSource::ContractFallback || $isTimeOnlyProfile)
                && $contractDailyTargetNetMinutes !== null
                && $contractDailyTargetNetMinutes > 0
            ) {
                $formattedTarget = sprintf('%02d:%02d', intdiv($contractDailyTargetNetMinutes, 60), $contractDailyTargetNetMinutes % 60);

                return [
                    sprintf('Tages-Soll (Vertrag): %s', $formattedTarget),
                    $contractDailyTargetNetMinutes,
                    null,
                    ClockTargetSource::ContractFallback,
                    $targetSourceNote ?? ContractualClockTargetResolver::NOTE_CONTRACT_FALLBACK,
                ];
            }

            return [self::NO_PLANNED_SHIFT_LABEL, 0, null, ClockTargetSource::FreeDay, $targetSourceNote];
        }

        $windowLabel = $plannedShift->formatBlock1Start().' - '.$plannedShift->formatBlock1End();
        if ($plannedShift->hasSecondBlock()) {
            $windowLabel .= sprintf(
                ', %02d:%02d - %02d:%02d',
                $plannedShift->block2StartHour,
                $plannedShift->block2StartMinute,
                $plannedShift->block2EndHour,
                $plannedShift->block2EndMinute,
            );
        }
        foreach ($plannedShift->additionalBlocks as $extra) {
            $windowLabel .= sprintf(
                ', %02d:%02d - %02d:%02d',
                $extra['startHour'],
                $extra['startMinute'],
                $extra['endHour'],
                $extra['endMinute'],
            );
        }

        $firstStart = new TimeOfDay($plannedShift->block1StartHour, $plannedShift->block1StartMinute);
        $firstEnd = new TimeOfDay($plannedShift->block1EndHour, $plannedShift->block1EndMinute);
        $firstBlock = $firstEnd->isAfter($firstStart) ? new TimeRange($firstStart, $firstEnd) : null;

        $secondBlock = null;
        if ($plannedShift->hasSecondBlock()) {
            $secondStart = new TimeOfDay($plannedShift->block2StartHour ?? 0, $plannedShift->block2StartMinute ?? 0);
            $secondEnd = new TimeOfDay($plannedShift->block2EndHour ?? 0, $plannedShift->block2EndMinute ?? 0);
            if ($secondEnd->isAfter($secondStart)) {
                $secondBlock = new TimeRange($secondStart, $secondEnd);
            }
        }

        $additionalBlocks = [];
        foreach ($plannedShift->additionalBlocks as $extra) {
            $extraStart = new TimeOfDay($extra['startHour'], $extra['startMinute']);
            $extraEnd = new TimeOfDay($extra['endHour'], $extra['endMinute']);
            if ($extraEnd->isAfter($extraStart)) {
                $additionalBlocks[] = new TimeRange($extraStart, $extraEnd);
            }
        }

        $plannedGrossMinutes = $plannedShift->plannedDurationMinutes();
        if ($plannedGrossMinutes <= 0) {
            return [$windowLabel, 0, 0, ClockTargetSource::PlannedShift, $targetSourceNote];
        }

        $plannedBreakMinutes = $this->breakCalculator->calculate(
            firstBlock: $firstBlock,
            secondBlock: $secondBlock,
            isYouth: $isMinor,
            mode: $breakMode,
            note: $plannedShift->dayNote,
            additionalBlocks: $additionalBlocks,
        )->totalBreak->toInt();

        $plannedTargetNetMinutes = max(0, $plannedGrossMinutes - $plannedBreakMinutes);

        return [$windowLabel, $plannedTargetNetMinutes, $plannedGrossMinutes, ClockTargetSource::PlannedShift, $targetSourceNote];
    }
}
