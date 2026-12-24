<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Application\View;

use App\ShiftPlanning\Domain\SimpleScheduleCell;

final readonly class SimpleScheduleRowView
{
    /**
     * @param array<int, SimpleScheduleCell> $days Keyed by ISO dayOfWeek (1..5 or 1..7)
     */
    public function __construct(
        public string $staffId,
        public string $displayName,
        public bool $isOwnRow,
        public array $days,
    ) {
    }
}
