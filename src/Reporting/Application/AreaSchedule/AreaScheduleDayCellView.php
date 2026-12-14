<?php

declare(strict_types=1);

namespace App\Reporting\Application\AreaSchedule;

final readonly class AreaScheduleDayCellView
{
    /**
     * @param list<AreaScheduleDayEventView> $dayEvents
     */
    public function __construct(
        public int $dayOfWeek,
        public ?string $block1Formatted,
        public ?string $block2Formatted,
        public ?string $displayNote,
        public bool $isOnDuty,
        public array $dayEvents = [],
    ) {
    }
}
