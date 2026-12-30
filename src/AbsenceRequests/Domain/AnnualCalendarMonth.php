<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Domain;

final readonly class AnnualCalendarMonth
{
    /**
     * @param list<AnnualCalendarDay> $days
     */
    public function __construct(
        public int $monthNumber,
        public string $monthName,
        public int $leadingEmptyDays,
        public array $days,
    ) {
    }
}
