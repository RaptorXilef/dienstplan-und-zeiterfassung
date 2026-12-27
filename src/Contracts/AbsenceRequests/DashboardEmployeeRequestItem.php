<?php

declare(strict_types=1);

namespace App\Contracts\AbsenceRequests;

final readonly class DashboardEmployeeRequestItem
{
    public function __construct(
        public string $kind,
        public string $typeLabel,
        public string $dateLabel,
        public string $statusKey,
        public string $statusLabel,
        public string $sortTimestampIso,
    ) {
    }
}
