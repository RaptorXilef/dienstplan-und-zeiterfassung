<?php

declare(strict_types=1);

namespace App\TimeTracking\Domain;

use App\SharedKernel\Domain\Minutes;

final readonly class WeeklyClockProgressView
{
    /**
     * @param int $otherDaysCreditedNetMinutes Credited weekly net minutes excluding the current active day's live/stamped punch (workedMinutesThisWeek - currentDayCreditedNetMinutes)
     */
    public function __construct(
        public string $isoWeekLabel,
        public int $workedMinutesThisWeek,
        public int $weeklyTargetMinutes,
        public int $weeklyBalanceMinutes,
        public int $workedDaysCount,
        public int $contractWorkdays,
        public ClockTargetSource $targetSource,
        public int $otherDaysCreditedNetMinutes = 0,
    ) {
    }

    public function withCurrentDayCreditedNet(int $creditedNetMinutes): self
    {
        $safeCredited = max(0, $creditedNetMinutes);
        $worked = $this->otherDaysCreditedNetMinutes + $safeCredited;

        return new self(
            isoWeekLabel: $this->isoWeekLabel,
            workedMinutesThisWeek: $worked,
            weeklyTargetMinutes: $this->weeklyTargetMinutes,
            weeklyBalanceMinutes: $worked - $this->weeklyTargetMinutes,
            workedDaysCount: $this->workedDaysCount,
            contractWorkdays: $this->contractWorkdays,
            targetSource: $this->targetSource,
            otherDaysCreditedNetMinutes: $this->otherDaysCreditedNetMinutes,
        );
    }

    public function workedFormatted(): string
    {
        return Minutes::fromInt(max(0, $this->workedMinutesThisWeek))->format();
    }

    public function weeklyTargetFormatted(): string
    {
        return Minutes::fromInt(max(0, $this->weeklyTargetMinutes))->format();
    }

    public function weeklyBalanceFormatted(): string
    {
        if ($this->weeklyBalanceMinutes === 0) {
            return '+00:00';
        }

        return Minutes::fromInt($this->weeklyBalanceMinutes)->formatSigned();
    }

    public function balanceStatus(): string
    {
        if ($this->weeklyBalanceMinutes > 0) {
            return 'positive';
        }

        if ($this->weeklyBalanceMinutes < 0) {
            return 'negative';
        }

        return 'neutral';
    }
}
