<?php

declare(strict_types=1);

namespace App\Contracts\TimeTracking;

use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\UserId;

final readonly class ApprovedTimeCorrectionInput
{
    public function __construct(
        public FacilityId $facilityId,
        public StaffId $staffId,
        public string $workDateIso,
        public int $proposedStartHour,
        public int $proposedStartMinute,
        public int $proposedEndHour,
        public int $proposedEndMinute,
        public int $proposedBreakMinutes,
        public string $employeeReason,
        public UserId $approvedByUserId,
        public string $approvedByDisplayName,
        public string $correctionRequestId,
        public bool $proposedEndsNextDay = false,
    ) {
    }
}
