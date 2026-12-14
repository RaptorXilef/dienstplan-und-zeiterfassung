<?php

declare(strict_types=1);

namespace App\Contracts\TimeTracking;

use App\SharedKernel\Domain\StaffId;

final readonly class TrackedDaySummary
{
    public function __construct(
        public string $date,
        public StaffId $staffId,
        public int $checkInHour,
        public int $checkInMinute,
        public int $checkOutHour,
        public int $checkOutMinute,
        public int $recordedBreakMinutes,
        public int $effectiveBreakMinutes,
        public int $netMinutes,
        public bool $wasRetroactivelyEdited,
        public string $confirmationStatus,
        public ?int $secondBlockStartHour = null,
        public ?int $secondBlockStartMinute = null,
        public ?int $secondBlockEndHour = null,
        public ?int $secondBlockEndMinute = null,
        public ?string $physicalPresenceLabel = null,
        public ?string $spontaneousOvertimeReason = null,
        public bool $statutoryBreakWarningTriggered = false,
        public int $appliedBreakGraceMinutes = 0,
    ) {
    }
}
