<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Domain;

use App\SharedKernel\Domain\StaffId;

final readonly class AnnualCalendarRequestInput
{
    public function __construct(
        public string $requestId,
        public StaffId $staffId,
        public AbsenceRequestType $type,
        public AbsenceRequestStatus $status,
        public string $startDateIso,
        public string $endDateIso,
        public string $effectiveLabel,
        public ?string $customCode = null,
        public bool $recordedByManagement = false,
        public AbsenceEmployeeConfirmationStatus $employeeConfirmationStatus = AbsenceEmployeeConfirmationStatus::NotRequired,
        public ?string $hourlyWindow = null,
    ) {
    }
}
