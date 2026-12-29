<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Domain;

use App\SharedKernel\Domain\Minutes;
use App\SharedKernel\Domain\TimeRange;

final readonly class DailyShiftEntry
{
    /**
     * @param list<TimeRange> $additionalBlocks
     * @param list<TimeRange> $actualAdditionalBlocks
     */
    public function __construct(
        public ?TimeRange $firstBlock = null,
        public ?TimeRange $secondBlock = null,
        public ?string $note = null,
        public ?string $facilityDayInfo = null,
        public Minutes $manualBreakCorrection = new Minutes(0),
        public float $manualOvertimeCorrectionDecimalHours = 0.0,
        public Minutes $manualOvertimeCorrectionTime = new Minutes(0),
        public ?float $overrideWeeklyTargetHours = null,
        public ?TimeRange $actualFirstBlock = null,
        public ?TimeRange $actualSecondBlock = null,
        public ?Minutes $actualBreakCorrection = null,
        public ?bool $isYouthOverride = null,
        public bool $isInactiveDay = false,
        public bool $isExternalWorkDay = false,
        public ?Minutes $externalWorkDayDuration = null,
        public ?float $phaseWeeklyHours = null,
        public ?Minutes $customDailyTarget = null,
        public array $additionalBlocks = [],
        public array $actualAdditionalBlocks = [],
        public bool $isTrackedWorkTime = false,
        public bool $hasUnstampedScheduledShift = false,
        public ?int $trackedGrossMinutesOverride = null,
        public ?int $trackedBreakMinutesOverride = null,
        public ?int $phaseWeeklyWorkDays = null,
    ) {
        if (!is_finite($manualOvertimeCorrectionDecimalHours)) {
            throw new \InvalidArgumentException('Manual overtime correction decimal hours must be finite.');
        }

        if ($overrideWeeklyTargetHours !== null && (!is_finite($overrideWeeklyTargetHours) || $overrideWeeklyTargetHours < 0.0)) {
            throw new \InvalidArgumentException('Override weekly target hours must be a non-negative finite number.');
        }

        if ($phaseWeeklyHours !== null && (!is_finite($phaseWeeklyHours) || $phaseWeeklyHours < 0.0)) {
            throw new \InvalidArgumentException('Phase weekly hours must be a non-negative finite number.');
        }
    }

    public function hasActualOverride(): bool
    {
        return $this->actualFirstBlock !== null;
    }

    public function effectiveFirstBlock(): ?TimeRange
    {
        return $this->actualFirstBlock ?? $this->firstBlock;
    }

    public function effectiveSecondBlock(): ?TimeRange
    {
        return $this->actualFirstBlock !== null
            ? $this->actualSecondBlock
            : $this->secondBlock;
    }

    /**
     * @return list<TimeRange>
     */
    public function effectiveAdditionalBlocks(): array
    {
        return $this->actualFirstBlock !== null
            ? $this->actualAdditionalBlocks
            : $this->additionalBlocks;
    }

    /**
     * @return list<TimeRange>
     */
    public function allEffectiveBlocks(): array
    {
        $blocks = [];
        $first = $this->effectiveFirstBlock();
        if ($first !== null) {
            $blocks[] = $first;
        }
        $second = $this->effectiveSecondBlock();
        if ($second !== null) {
            $blocks[] = $second;
        }
        foreach ($this->effectiveAdditionalBlocks() as $extra) {
            $blocks[] = $extra;
        }

        return $blocks;
    }

    public function effectiveBreakCorrection(): Minutes
    {
        return ($this->actualFirstBlock !== null && $this->actualBreakCorrection !== null)
            ? $this->actualBreakCorrection
            : $this->manualBreakCorrection;
    }

    public function hasAnyEntry(AbsenceCodeCatalog $catalog = new AbsenceCodeCatalog()): bool
    {
        if ($this->isInactiveDay) {
            return false;
        }

        if (
            $this->firstBlock !== null
            || $this->secondBlock !== null
            || $this->additionalBlocks !== []
            || $this->actualFirstBlock !== null
            || $this->actualSecondBlock !== null
            || $this->actualAdditionalBlocks !== []
        ) {
            return true;
        }

        if ($this->isExternalWorkDay || $this->hasUnstampedScheduledShift) {
            return true;
        }

        if ($this->isTrackedWorkTime && ($this->trackedGrossMinutesOverride ?? 0) > 0) {
            return true;
        }

        if ($this->note !== null && trim($this->note) !== '') {
            return true;
        }

        if ($catalog->isFacilityFreeDay($this->facilityDayInfo)) {
            return true;
        }

        if (!$this->manualBreakCorrection->isZero()) {
            return true;
        }

        if ($this->manualOvertimeCorrectionDecimalHours !== 0.0) {
            return true;
        }

        return !$this->manualOvertimeCorrectionTime->isZero();
    }
}
