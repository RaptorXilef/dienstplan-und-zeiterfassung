<?php

declare(strict_types=1);

namespace App\Automation\Domain\AutoSchedule;

use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\SharedKernel\Domain\Minutes;
use App\ShiftPlanning\Domain\AbsenceCategory;
use App\ShiftPlanning\Domain\AbsenceCodeCatalog;
use App\ShiftPlanning\Domain\BreakCalculationMode;
use App\ShiftPlanning\Domain\BreakCalculator;

final readonly class DailyShiftDurationCalculator
{
    public const int ADULT_MAX_DAILY_NET_MINUTES = 600;
    public const int MINOR_MAX_DAILY_NET_MINUTES = 480;
    public const int ADULT_MIN_REST_MINUTES = 660;
    public const int MINOR_MIN_REST_MINUTES = 720;

    public function __construct(
        private BreakCalculator $breakCalculator = new BreakCalculator(),
        private AbsenceCodeCatalog $absenceCatalog = new AbsenceCodeCatalog(),
    ) {
    }

    public function calculate(
        StaffMemberRecord $staff,
        BreakCalculationMode $breakMode,
        ?EmployeeWeekRecord $existingRow = null,
        bool $enforceMaxDailyWorkTime = true,
        ?bool $isMinorOverride = null,
        ?float $weeklyHoursOverride = null,
        ?int $weeklyWorkDaysOverride = null,
    ): DailyShiftDuration {
        $baseWorkdays = $weeklyWorkDaysOverride
            ?? ($existingRow !== null && $existingRow->weeklyWorkDaysOverride !== null
                ? $existingRow->weeklyWorkDaysOverride
                : $staff->weeklyWorkDays);
        $targetReductionDays = 0;

        if ($existingRow !== null) {
            foreach ($existingRow->days as $dayEntry) {
                if ($this->absenceCatalog->classify($dayEntry->dayNote) === AbsenceCategory::NonWorkingDayTargetReduction) {
                    ++$targetReductionDays;
                }
            }
        }

        $effectiveWorkdays = max(0, $baseWorkdays - $targetReductionDays);
        if ($effectiveWorkdays === 0) {
            return new DailyShiftDuration(
                targetNetMinutes: 0,
                breakMinutes: 0,
                grossMinutes: 0,
                effectiveWorkdays: 0,
                cappedAtLegalMax: false,
            );
        }

        $weeklyHours = $weeklyHoursOverride ?? $staff->weeklyHours;
        $rawTargetNet = (int) round(($weeklyHours * 60.0) / $effectiveWorkdays);
        $isMinor = $isMinorOverride ?? $staff->isMinor;

        return $this->calculateForTargetNetMinutes(
            rawTargetNetMinutes: $rawTargetNet,
            isMinor: $isMinor,
            breakMode: $breakMode,
            enforceMaxDailyWorkTime: $enforceMaxDailyWorkTime,
            effectiveWorkdays: $effectiveWorkdays,
        );
    }

    public function calculateForTargetNetMinutes(
        int $rawTargetNetMinutes,
        bool $isMinor,
        BreakCalculationMode $breakMode,
        bool $enforceMaxDailyWorkTime = true,
        int $effectiveWorkdays = 1,
    ): DailyShiftDuration {
        $maxNet = $this->maxDailyNetMinutes($isMinor);
        $capped = false;

        if ($enforceMaxDailyWorkTime && $rawTargetNetMinutes > $maxNet) {
            $targetNet = $maxNet;
            $capped = true;
        } else {
            $targetNet = max(0, $rawTargetNetMinutes);
        }

        if ($targetNet === 0) {
            return new DailyShiftDuration(
                targetNetMinutes: 0,
                breakMinutes: 0,
                grossMinutes: 0,
                effectiveWorkdays: $effectiveWorkdays,
                cappedAtLegalMax: $capped,
            );
        }

        $grossMinutes = $this->resolveGrossMinutesForTargetNet($targetNet, $isMinor, $breakMode);
        $breakMinutes = $this->breakCalculator->lookupTableBreak(
            new Minutes($grossMinutes),
            $isMinor,
            $breakMode,
        )->value;

        return new DailyShiftDuration(
            targetNetMinutes: $targetNet,
            breakMinutes: $breakMinutes,
            grossMinutes: $grossMinutes,
            effectiveWorkdays: $effectiveWorkdays,
            cappedAtLegalMax: $capped,
        );
    }

    public function maxDailyNetMinutes(bool $isMinor): int
    {
        return $isMinor ? self::MINOR_MAX_DAILY_NET_MINUTES : self::ADULT_MAX_DAILY_NET_MINUTES;
    }

    public function minRestMinutes(bool $isMinor): int
    {
        return $isMinor ? self::MINOR_MIN_REST_MINUTES : self::ADULT_MIN_REST_MINUTES;
    }

    private function resolveGrossMinutesForTargetNet(
        int $targetNetMinutes,
        bool $isMinor,
        BreakCalculationMode $breakMode,
    ): int {
        $maxBreak = $isMinor
            ? BreakCalculator::YOUTH_MAX_BREAK_MINUTES
            : BreakCalculator::ADULT_MAX_BREAK_MINUTES;

        for ($gross = $targetNetMinutes; $gross <= $targetNetMinutes + $maxBreak; ++$gross) {
            $break = $this->breakCalculator->lookupTableBreak(
                new Minutes($gross),
                $isMinor,
                $breakMode,
            )->value;

            if (($gross - $break) >= $targetNetMinutes) {
                return $gross;
            }
        }

        return $targetNetMinutes + $maxBreak;
    }
}
