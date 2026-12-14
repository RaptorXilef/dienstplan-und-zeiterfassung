<?php

declare(strict_types=1);

namespace App\Reporting\Application\Dashboard;

final readonly class DashboardDayEventView
{
    public function __construct(
        public string $code,
        public string $title,
        public ?string $timeRange,
        public ?string $targetAreaName,
        public ?string $note,
        public ?string $privateNote,
    ) {
    }
}
