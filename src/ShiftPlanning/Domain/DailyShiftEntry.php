<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Domain;

use App\SharedKernel\Domain\Minutes;
use App\SharedKernel\Domain\TimeRange;

final readonly class DailyShiftEntry
{
    public function __construct(
        public ?TimeRange $firstBlock = null,
        public ?TimeRange $secondBlock = null,
        public ?string $note = null,
        public ?string $facilityDayInfo = null,
        public Minutes $manualBreakCorrection = new Minutes(0),
        public float $manualOvertimeCorrectionDecimalHours = 0.0,
        public Minutes $manualOvertimeCorrectionTime = new Minutes(0),
        public ?float $overrideWeeklyTargetHours = null,
    ) {
        if (!is_finite($manualOvertimeCorrectionDecimalHours)) {
            throw new \InvalidArgumentException('Manual overtime correction decimal hours must be finite.');
        }

        if ($overrideWeeklyTargetHours !== null && (!is_finite($overrideWeeklyTargetHours) || $overrideWeeklyTargetHours < 0.0)) {
            throw new \InvalidArgumentException('Override weekly target hours must be a non-negative finite number.');
        }
    }

    public function hasAnyEntry(AbsenceCodeCatalog $catalog = new AbsenceCodeCatalog()): bool
    {
        if ($this->firstBlock !== null || $this->secondBlock !== null) {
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
