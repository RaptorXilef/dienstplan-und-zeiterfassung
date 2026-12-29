<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Domain;

use App\SharedKernel\Domain\Minutes;
use App\SharedKernel\Domain\ScheduleCodeCatalog;
use App\SharedKernel\Domain\TimeRange;

final readonly class BreakCalculator
{
    public const int MIN_CREDITED_GAP_SECONDS = 870;

    public const int ADULT_BLOCK_THRESHOLD_MINUTES = 360;
    public const int ADULT_FIRST_RAMP_END_MINUTES = 390;
    public const int ADULT_SECOND_THRESHOLD_MINUTES = 540;
    public const int ADULT_SECOND_RAMP_END_MINUTES = 555;
    public const int ADULT_FIRST_STEP_BREAK_MINUTES = 30;
    public const int ADULT_MAX_BREAK_MINUTES = 45;

    public const int YOUTH_BLOCK_THRESHOLD_MINUTES = 270;
    public const int YOUTH_FIRST_RAMP_END_MINUTES = 300;
    public const int YOUTH_SECOND_THRESHOLD_MINUTES = 360;
    public const int YOUTH_SECOND_RAMP_END_MINUTES = 390;
    public const int YOUTH_FIRST_STEP_BREAK_MINUTES = 30;
    public const int YOUTH_MAX_BREAK_MINUTES = 60;

    private AbsenceCodeCatalog $catalog;

    public function __construct(
        ?AbsenceCodeCatalog $catalog = null,
        ?ScheduleCodeCatalog $customCatalog = null,
    ) {
        $this->catalog = $customCatalog !== null
            ? new AbsenceCodeCatalog($customCatalog)
            : ($catalog ?? new AbsenceCodeCatalog());
    }

    public function isGapCredited(int $gapSeconds): bool
    {
        return $gapSeconds >= self::MIN_CREDITED_GAP_SECONDS;
    }

    public function lookupTableBreak(
        Minutes $workDuration,
        bool $isYouth,
        BreakCalculationMode $mode,
    ): Minutes {
        $minutes = $workDuration->value;

        if ($minutes <= 0) {
            return Minutes::zero();
        }

        if ($isYouth) {
            return $this->lookupYouthTableBreak($minutes, $mode);
        }

        return $this->lookupAdultTableBreak($minutes, $mode);
    }

    /**
     * @param list<TimeRange> $additionalBlocks
     */
    public function calculate(
        ?TimeRange $firstBlock,
        ?TimeRange $secondBlock,
        bool $isYouth,
        BreakCalculationMode $mode,
        ?string $note = null,
        ?string $facilityDayInfo = null,
        Minutes $manualCorrection = new Minutes(0),
        array $additionalBlocks = [],
    ): BreakCalculationResult {
        $automaticBreak = $this->calculateAutomaticBreak(
            $firstBlock,
            $secondBlock,
            $isYouth,
            $mode,
            $note,
            $facilityDayInfo,
            $additionalBlocks,
        );

        $totalBreak = Minutes::zero()->max($automaticBreak->add($manualCorrection));

        return new BreakCalculationResult(
            automaticBreak: $automaticBreak,
            totalBreak: $totalBreak,
        );
    }

    /**
     * @param list<TimeRange> $additionalBlocks
     */
    private function calculateAutomaticBreak(
        ?TimeRange $firstBlock,
        ?TimeRange $secondBlock,
        bool $isYouth,
        BreakCalculationMode $mode,
        ?string $note,
        ?string $facilityDayInfo,
        array $additionalBlocks = [],
    ): Minutes {
        if ($this->catalog->isFacilityFreeDay($facilityDayInfo)) {
            return Minutes::zero();
        }

        if ($this->catalog->isBreakExempt($note)) {
            return Minutes::zero();
        }

        $validFirst = ($firstBlock !== null && $firstBlock->isValid()) ? $firstBlock : null;
        $validSecond = ($secondBlock !== null && $secondBlock->isValid()) ? $secondBlock : null;

        /** @var list<TimeRange> $validAdditional */
        $validAdditional = [];
        foreach ($additionalBlocks as $extraBlock) {
            if ($extraBlock->isValid()) {
                $validAdditional[] = $extraBlock;
            }
        }

        $maxBreak = $isYouth ? self::YOUTH_MAX_BREAK_MINUTES : self::ADULT_MAX_BREAK_MINUTES;

        /** @var list<TimeRange> $allBlocks */
        $allBlocks = [];
        if ($validFirst !== null) {
            $allBlocks[] = $validFirst;
        }
        if ($validSecond !== null) {
            $allBlocks[] = $validSecond;
        }
        foreach ($validAdditional as $extraBlock) {
            $allBlocks[] = $extraBlock;
        }

        usort(
            $allBlocks,
            static fn (TimeRange $a, TimeRange $b): int => $a->start->toMinutesSinceMidnight() <=> $b->start->toMinutesSinceMidnight(),
        );

        $totalWorked = Minutes::zero();
        foreach ($allBlocks as $block) {
            $totalWorked = $totalWorked->add($block->duration());
        }

        $intrinsicBlockBreak = Minutes::zero();
        $creditedGapMinutes = Minutes::zero();
        $blockCount = count($allBlocks);
        if ($blockCount > 0) {
            $currentStretchMinutes = $allBlocks[0]->duration()->value;
            for ($i = 1; $i < $blockCount; ++$i) {
                $gap = $allBlocks[$i - 1]->gapTo($allBlocks[$i]);
                $blockMinutes = $allBlocks[$i]->duration()->value;
                if ($this->isGapCredited($gap->toSeconds())) {
                    $intrinsicBlockBreak = $intrinsicBlockBreak->add(
                        $this->lookupTableBreak(Minutes::fromInt($currentStretchMinutes), $isYouth, $mode),
                    );
                    $currentStretchMinutes = $blockMinutes;
                    $creditedGapMinutes = $creditedGapMinutes->add($gap);
                } else {
                    $currentStretchMinutes += $blockMinutes;
                }
            }
            $intrinsicBlockBreak = $intrinsicBlockBreak->add(
                $this->lookupTableBreak(Minutes::fromInt($currentStretchMinutes), $isYouth, $mode),
            );
        }

        $dayTableBreak = $this->lookupTableBreak($totalWorked, $isYouth, $mode);
        $gapReducedDayBreak = Minutes::zero()->max($dayTableBreak->subtract($creditedGapMinutes));

        return $intrinsicBlockBreak->max($gapReducedDayBreak)->min(new Minutes($maxBreak));
    }

    private function lookupAdultTableBreak(int $minutes, BreakCalculationMode $mode): Minutes
    {
        if ($mode === BreakCalculationMode::FullDeduction) {
            if ($minutes <= self::ADULT_BLOCK_THRESHOLD_MINUTES) {
                return Minutes::zero();
            }

            if ($minutes <= self::ADULT_SECOND_THRESHOLD_MINUTES) {
                return new Minutes(self::ADULT_FIRST_STEP_BREAK_MINUTES);
            }

            return new Minutes(self::ADULT_MAX_BREAK_MINUTES);
        }

        if ($minutes <= self::ADULT_BLOCK_THRESHOLD_MINUTES) {
            return Minutes::zero();
        }

        if ($minutes < self::ADULT_FIRST_RAMP_END_MINUTES) {
            return new Minutes($minutes - self::ADULT_BLOCK_THRESHOLD_MINUTES);
        }

        if ($minutes <= self::ADULT_SECOND_THRESHOLD_MINUTES) {
            return new Minutes(self::ADULT_FIRST_STEP_BREAK_MINUTES);
        }

        if ($minutes < self::ADULT_SECOND_RAMP_END_MINUTES) {
            return new Minutes(self::ADULT_FIRST_STEP_BREAK_MINUTES + ($minutes - self::ADULT_SECOND_THRESHOLD_MINUTES));
        }

        return new Minutes(self::ADULT_MAX_BREAK_MINUTES);
    }

    private function lookupYouthTableBreak(int $minutes, BreakCalculationMode $mode): Minutes
    {
        if ($mode === BreakCalculationMode::FullDeduction) {
            if ($minutes <= self::YOUTH_BLOCK_THRESHOLD_MINUTES) {
                return Minutes::zero();
            }

            if ($minutes <= self::YOUTH_SECOND_THRESHOLD_MINUTES) {
                return new Minutes(self::YOUTH_FIRST_STEP_BREAK_MINUTES);
            }

            return new Minutes(self::YOUTH_MAX_BREAK_MINUTES);
        }

        if ($minutes <= self::YOUTH_BLOCK_THRESHOLD_MINUTES) {
            return Minutes::zero();
        }

        if ($minutes < self::YOUTH_FIRST_RAMP_END_MINUTES) {
            return new Minutes($minutes - self::YOUTH_BLOCK_THRESHOLD_MINUTES);
        }

        if ($minutes <= self::YOUTH_SECOND_THRESHOLD_MINUTES) {
            return new Minutes(self::YOUTH_FIRST_STEP_BREAK_MINUTES);
        }

        if ($minutes < self::YOUTH_SECOND_RAMP_END_MINUTES) {
            return new Minutes(self::YOUTH_FIRST_STEP_BREAK_MINUTES + ($minutes - self::YOUTH_SECOND_THRESHOLD_MINUTES));
        }

        return new Minutes(self::YOUTH_MAX_BREAK_MINUTES);
    }
}
