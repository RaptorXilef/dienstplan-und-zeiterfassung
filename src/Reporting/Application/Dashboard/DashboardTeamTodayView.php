<?php

declare(strict_types=1);

namespace App\Reporting\Application\Dashboard;

final readonly class DashboardTeamTodayView
{
    public function __construct(
        public int $totalActiveStaffCount,
        public int $scheduledOnDutyCount,
        public int $absentCount,
        public int $unplannedCount,
        public bool $isAreaScoped,
        public ?string $facilityDayNotice,
        public bool $isFacilityHoliday,
    ) {
    }
}
