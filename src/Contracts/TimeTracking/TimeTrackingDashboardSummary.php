<?php

declare(strict_types=1);

namespace App\Contracts\TimeTracking;

final readonly class TimeTrackingDashboardSummary
{
    /**
     * @param list<OpenPastTimeRecordSummary> $employeeOpenPastPunches
     * @param list<LiveStaffPresenceEntry>    $todayStaffPresences
     */
    public function __construct(
        public ?DashboardPunchStatus $employeeTodayStatus = null,
        public int $employeePendingEditConfirmationsCount = 0,
        public int $employeeDisputedEditsCount = 0,
        public int $activeManagementAlertsCount = 0,
        public int $pendingEmployeeConfirmationsTotal = 0,
        public int $disputedEditsTotal = 0,
        public array $employeeOpenPastPunches = [],
        public int $openPastPunchesTotal = 0,
        public array $todayStaffPresences = [],
    ) {
    }

    public static function empty(): self
    {
        return new self();
    }
}
