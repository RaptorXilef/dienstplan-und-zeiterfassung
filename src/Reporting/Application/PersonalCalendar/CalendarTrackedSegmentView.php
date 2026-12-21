<?php

declare(strict_types=1);

namespace App\Reporting\Application\PersonalCalendar;

final readonly class CalendarTrackedSegmentView
{
    public function __construct(
        public string $start,
        public string $end,
        public string $rangeLabel,
        public bool $isRemote,
        public string $locationLabel,
        public string $locationShortLabel,
    ) {
    }
}
