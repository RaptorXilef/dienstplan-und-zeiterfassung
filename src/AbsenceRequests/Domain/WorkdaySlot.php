<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Domain;

final readonly class WorkdaySlot
{
    public function __construct(
        public string $dateIso,
        public int $isoYear,
        public int $weekNumber,
        public int $dayOfWeek,
    ) {
        if ($dayOfWeek < 1 || $dayOfWeek > 5) {
            throw new \InvalidArgumentException(sprintf('Workday dayOfWeek must be between 1 and 5, got %d.', $dayOfWeek));
        }
    }
}
