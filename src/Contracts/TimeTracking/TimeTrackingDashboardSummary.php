<?php

declare(strict_types=1);

namespace App\Contracts\TimeTracking;

final readonly class TimeTrackingDashboardSummary
{
    public function __construct(
        public ?DashboardPunchStatus $employeeTodayStatus = null,
        public int $employeePendingEditConfirmationsCount = 0,
        public int $employeeDisputedEditsCount = 0,
        public int $activeManagementAlertsCount = 0,
        public int $pendingEmployeeConfirmationsTotal = 0,
        public int $disputedEditsTotal = 0,
    ) {
    }

    public static function empty(): self
    {
        return new self();
    }
}
