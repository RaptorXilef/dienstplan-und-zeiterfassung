<?php

declare(strict_types=1);

namespace App\Reporting\Application\Dashboard;

final readonly class DashboardDayShiftView
{
    /**
     * @param list<DashboardDayEventView> $dayEvents
     */
    public function __construct(
        public string $dateIso,
        public string $dateLabel,
        public string $weekdayLabel,
        public int $isoYear,
        public int $isoWeek,
        public ?string $block1Formatted,
        public ?string $block2Formatted,
        public ?string $dayNote,
        public ?string $facilityDayNotice,
        public bool $isFacilityHoliday,
        public array $dayEvents,
        public bool $isToday = false,
        public ?string $areaOverrideLabel = null,
        public ?string $secondmentLabel = null,
        public ?string $shiftChangeLabel = null,
    ) {
    }

    public function hasShiftBlocks(): bool
    {
        return $this->block1Formatted !== null || $this->block2Formatted !== null;
    }

    public function hasHighlights(): bool
    {
        return $this->areaOverrideLabel !== null
            || $this->secondmentLabel !== null
            || $this->shiftChangeLabel !== null
            || $this->dayEvents !== [];
    }
}
