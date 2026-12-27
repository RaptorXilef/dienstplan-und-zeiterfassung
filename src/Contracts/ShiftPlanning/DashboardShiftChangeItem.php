<?php

declare(strict_types=1);

namespace App\Contracts\ShiftPlanning;

final readonly class DashboardShiftChangeItem
{
    public function __construct(
        public string $typeLabel,
        public string $dateLabel,
        public string $statusKey,
        public string $statusLabel,
        public string $sortTimestampIso,
    ) {
    }
}
