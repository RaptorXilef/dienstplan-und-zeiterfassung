<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Domain;

use App\SharedKernel\Domain\Minutes;

final readonly class BreakCalculationResult
{
    public function __construct(
        public Minutes $automaticBreak,
        public Minutes $manualCorrection,
        public Minutes $totalBreak,
    ) {
    }
}
