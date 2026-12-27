<?php

declare(strict_types=1);

namespace App\Reporting\Application\Dashboard;

final readonly class DashboardLivePresencePersonView
{
    public function __construct(
        public string $staffDisplayName,
        public ?string $areaName,
        public ?string $sinceFormatted,
        public bool $isRemote,
    ) {
    }
}
