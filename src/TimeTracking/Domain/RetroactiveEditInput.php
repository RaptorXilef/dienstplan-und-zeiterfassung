<?php

declare(strict_types=1);

namespace App\TimeTracking\Domain;

final readonly class RetroactiveEditInput
{
    /**
     * @param list<TimeInterval> $newSegments
     * @param list<TimeInterval> $newBreaks
     */
    public function __construct(
        public string $workDate,
        public array $newSegments,
        public array $newBreaks,
        public int $newStampedBreakMinutes,
        public string $reason,
    ) {
    }
}
