<?php

declare(strict_types=1);

namespace App\Contracts\TimeTracking;

final readonly class LiveStaffPresenceEntry
{
    public function __construct(
        public string $staffId,
        public DashboardPunchStatus $status,
        public ?string $sinceFormatted = null,
        public bool $isRemote = false,
    ) {
    }
}
