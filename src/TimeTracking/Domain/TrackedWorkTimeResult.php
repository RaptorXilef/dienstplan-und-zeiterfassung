<?php

declare(strict_types=1);

namespace App\TimeTracking\Domain;

use App\SharedKernel\Domain\Minutes;

final readonly class TrackedWorkTimeResult
{
    public function __construct(
        public Minutes $grossMinutes,
        public Minutes $stampedBreakMinutes,
        public Minutes $statutoryBreakMinutes,
        public Minutes $effectiveBreakMinutes,
        public Minutes $statutoryBreakTopUpMinutes,
        public Minutes $netMinutes,
    ) {
    }

    public function hasStatutoryBreakTopUp(): bool
    {
        return $this->statutoryBreakTopUpMinutes->isPositive();
    }
}
