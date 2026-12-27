<?php

declare(strict_types=1);

namespace App\Reporting\Application\Dashboard;

final readonly class DashboardLivePresenceSimpleView
{
    public function __construct(
        public string $staffDisplayName,
        public ?string $areaName,
    ) {
    }
}
