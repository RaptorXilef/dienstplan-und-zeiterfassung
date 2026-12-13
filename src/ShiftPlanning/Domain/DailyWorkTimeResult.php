<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Domain;

use App\SharedKernel\Domain\Minutes;

final readonly class DailyWorkTimeResult
{
    public function __construct(
        public Minutes $workedTime,
        public Minutes $grossTime,
        public Minutes $automaticBreakTime,
        public Minutes $breakTime,
        public Minutes $manualCorrectionTime,
        public Minutes $netTime,
        public ?AbsenceCategory $absenceCategory,
    ) {
    }
}
