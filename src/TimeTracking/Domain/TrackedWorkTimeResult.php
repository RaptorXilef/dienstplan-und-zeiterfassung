<?php

declare(strict_types=1);

namespace App\TimeTracking\Domain;

use App\SharedKernel\Domain\Minutes;

final readonly class TrackedWorkTimeResult
{
    public Minutes $rawStampedBreakMinutes;

    public function __construct(
        public Minutes $grossMinutes,
        public Minutes $stampedBreakMinutes,
        public Minutes $statutoryBreakMinutes,
        public Minutes $effectiveBreakMinutes,
        public Minutes $statutoryBreakTopUpMinutes,
        public Minutes $netMinutes,
        ?Minutes $rawStampedBreakMinutes = null,
        public Minutes $appliedBreakGraceMinutes = new Minutes(0),
        public bool $statutoryBreakWarningTriggered = false,
        public ?string $statutoryBreakWarningMessage = null,
        public int $spontaneousOvertimeMinutes = 0,
    ) {
        $this->rawStampedBreakMinutes = $rawStampedBreakMinutes ?? $stampedBreakMinutes;
    }

    public function hasStatutoryBreakTopUp(): bool
    {
        return $this->statutoryBreakTopUpMinutes->isPositive();
    }

    public function hasAppliedBreakGrace(): bool
    {
        return $this->appliedBreakGraceMinutes->isPositive();
    }
}
