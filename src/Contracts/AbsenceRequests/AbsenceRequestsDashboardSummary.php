<?php

declare(strict_types=1);

namespace App\Contracts\AbsenceRequests;

final readonly class AbsenceRequestsDashboardSummary
{
    public function __construct(
        public int $employeePendingAbsenceRequestsCount = 0,
        public int $employeePendingTimeCorrectionRequestsCount = 0,
        public int $managementPendingAbsenceRequestsCount = 0,
        public int $managementPendingTimeCorrectionRequestsCount = 0,
    ) {
    }

    public static function empty(): self
    {
        return new self();
    }
}
