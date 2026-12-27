<?php

declare(strict_types=1);

namespace App\Reporting\Application\Dashboard;

final readonly class DashboardLivePresenceView
{
    /**
     * @param list<DashboardLivePresencePersonView> $workingStaff
     * @param list<DashboardLivePresencePersonView> $onBreakStaff
     * @param list<DashboardLivePresenceSimpleView> $plannedNotClockedInStaff
     * @param list<DashboardLivePresenceSimpleView> $absentStaff
     */
    public function __construct(
        public bool $timeTrackingEnabled,
        public bool $isAreaScoped,
        public int $workingCount,
        public int $onBreakCount,
        public int $plannedNotClockedInCount,
        public int $checkedOutCount,
        public int $absentCount,
        public array $workingStaff,
        public array $onBreakStaff,
        public array $plannedNotClockedInStaff,
        public array $absentStaff,
    ) {
    }
}
