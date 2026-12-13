<?php

declare(strict_types=1);

namespace App\Automation\Domain\AutoSchedule;

final readonly class DailyShiftDuration
{
    public function __construct(
        public int $targetNetMinutes,
        public int $breakMinutes,
        public int $grossMinutes,
        public int $effectiveWorkdays,
        public bool $cappedAtLegalMax = false,
    ) {
    }
}
