<?php

declare(strict_types=1);

namespace App\Reporting\Application\AreaSchedule;

final readonly class AreaDayCoverageView
{
    public function __construct(
        public int $dayOfWeek,
        public int $staffOnDutyCount,
        public ?string $earliestArrival,
        public ?string $latestDeparture,
    ) {
    }
}
