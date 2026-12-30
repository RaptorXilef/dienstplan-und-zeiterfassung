<?php

declare(strict_types=1);

namespace App\Contracts\AbsenceRequests;

final readonly class AbsenceRequestsDashboardSummary
{
    /**
     * @param list<DashboardEmployeeRequestItem> $employeeOpenRequests
     * @param list<DashboardEmployeeRequestItem> $employeeRecentDecidedRequests
     */
    public function __construct(
        public int $employeePendingAbsenceRequestsCount = 0,
        public int $employeePendingTimeCorrectionRequestsCount = 0,
        public int $managementPendingAbsenceRequestsCount = 0,
        public int $managementPendingTimeCorrectionRequestsCount = 0,
        public int $employeePendingRemoteWorkRequestsCount = 0,
        public array $employeeOpenRequests = [],
        public array $employeeRecentDecidedRequests = [],
        public int $employeePendingAbsenceConfirmationsCount = 0,
    ) {
    }

    public static function empty(): self
    {
        return new self();
    }
}
