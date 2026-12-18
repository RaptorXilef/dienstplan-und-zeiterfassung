<?php

declare(strict_types=1);

namespace App\SharedKernel\Infrastructure\Twig;

final readonly class FacilitySubnavContext
{
    public function __construct(
        public string $facilityId,
        public bool $dashboard = false,
        public bool $schedule = false,
        public bool $scheduleReleases = false,
        public bool $changes = false,
        public bool $myEvents = false,
        public bool $timeTracking = false,
        public bool $timeTrackingOverviewOnly = false,
        public bool $overtimeCredits = false,
        public bool $reports = false,
        public bool $requests = false,
        public bool $automation = false,
        public bool $staff = false,
        public bool $workspace = false,
        public bool $accounts = false,
        public bool $settings = false,
    ) {
    }

    public static function empty(string $facilityId): self
    {
        return new self(facilityId: $facilityId);
    }
}
