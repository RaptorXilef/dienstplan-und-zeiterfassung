<?php

declare(strict_types=1);

namespace App\TimeTracking\Domain;

use App\SharedKernel\Domain\Minutes;

final readonly class LiveDayWorkSummary
{
    public function __construct(
        public string $plannedWindowLabel,
        public int $plannedTargetNetMinutes,
        public int $presenceGrossMinutes,
        public int $stampedBreakMinutes,
        public int $effectiveBreakMinutes,
        public int $creditedNetMinutes,
        public int $overtimeDeltaMinutes,
        public bool $isLiveProjection,
        public int $statutoryBreakMinutes = 0,
        public int $statutoryBreakTopUpMinutes = 0,
        public int $appliedBreakGraceMinutes = 0,
        public int $presenceSubminuteSeconds = 0,
        public int $breakSubminuteSeconds = 0,
    ) {
    }

    public function hasPlannedShift(): bool
    {
        return $this->plannedTargetNetMinutes > 0 || $this->plannedWindowLabel !== 'Kein Dienst geplant';
    }

    public function plannedTargetNetFormatted(): string
    {
        return Minutes::fromInt($this->plannedTargetNetMinutes)->format();
    }

    public function presenceGrossFormatted(): string
    {
        return Minutes::fromInt($this->presenceGrossMinutes)->format();
    }

    public function creditedNetFormatted(): string
    {
        return Minutes::fromInt($this->creditedNetMinutes)->format();
    }

    public function overtimeDeltaFormatted(): string
    {
        if ($this->overtimeDeltaMinutes === 0) {
            return '+00:00';
        }

        return Minutes::fromInt($this->overtimeDeltaMinutes)->formatSigned();
    }

    public function overtimeStatus(): string
    {
        if ($this->overtimeDeltaMinutes > 0) {
            return 'positive';
        }

        if ($this->overtimeDeltaMinutes < 0) {
            return 'negative';
        }

        return 'neutral';
    }
}
