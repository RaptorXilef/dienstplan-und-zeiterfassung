<?php

declare(strict_types=1);

namespace App\Contracts\TimeTracking;

final readonly class EmployeeUpcomingScheduleSummary
{
    public function __construct(
        public PlannedShiftPreview $today,
        public ?PlannedShiftPreview $nextWorkday,
        public ?string $interveningAbsenceSummary = null,
    ) {
    }
}
