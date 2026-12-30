<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Domain;

use App\SharedKernel\Domain\StaffId;

final readonly class AnnualCalendarSickInput
{
    public function __construct(
        public StaffId $staffId,
        public SickLeaveType $sickLeaveType,
        public string $startDateIso,
        public string $endDateIso,
    ) {
    }
}
