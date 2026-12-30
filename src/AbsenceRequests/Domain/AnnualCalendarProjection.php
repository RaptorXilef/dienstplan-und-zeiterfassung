<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Domain;

final readonly class AnnualCalendarProjection
{
    /**
     * @param list<AnnualCalendarMonth>        $months
     * @param array<string, AnnualCalendarDay> $daysByDateIso
     */
    public function __construct(
        public int $year,
        public ?string $selectedAreaId,
        public ?string $selectedAreaName,
        public bool $canViewSensitive,
        public array $months,
        public array $daysByDateIso,
        public int $totalApprovedAbsenceDays,
        public int $totalPendingRequestDays,
        public int $reachedDaysCount,
        public int $tightDaysCount,
    ) {
    }
}
