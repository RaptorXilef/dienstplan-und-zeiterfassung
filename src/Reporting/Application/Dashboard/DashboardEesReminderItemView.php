<?php

declare(strict_types=1);

namespace App\Reporting\Application\Dashboard;

final readonly class DashboardEesReminderItemView
{
    public function __construct(
        public int $year,
        public int $month,
        public string $monthLabel,
        public bool $changedAfterSignature,
    ) {
    }
}
