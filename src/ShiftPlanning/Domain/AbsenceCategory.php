<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Domain;

enum AbsenceCategory: string
{
    case FullPaid = 'full_paid';
    case PartialQuarter = 'partial_quarter';
    case PartialHalf = 'partial_half';
    case PartialThreeQuarters = 'partial_three_quarters';
    case UnpaidNoTargetReduction = 'unpaid_no_target_reduction';
    case NonWorkingDayTargetReduction = 'non_working_day_target_reduction';
    case InfoOnly = 'info_only';
    case NoBreakOverride = 'no_break_override';

    public function paidFactor(): float
    {
        return match ($this) {
            self::FullPaid => 1.0,
            self::PartialQuarter => 0.25,
            self::PartialHalf => 0.5,
            self::PartialThreeQuarters => 0.75,
            self::UnpaidNoTargetReduction,
            self::NonWorkingDayTargetReduction,
            self::InfoOnly,
            self::NoBreakOverride => 0.0,
        };
    }

    public function isPartialPaid(): bool
    {
        return match ($this) {
            self::PartialQuarter,
            self::PartialHalf,
            self::PartialThreeQuarters => true,
            default => false,
        };
    }

    public function waivesAutomaticBreak(): bool
    {
        return match ($this) {
            self::FullPaid,
            self::UnpaidNoTargetReduction,
            self::NonWorkingDayTargetReduction,
            self::NoBreakOverride => true,
            self::PartialQuarter,
            self::PartialHalf,
            self::PartialThreeQuarters,
            self::InfoOnly => false,
        };
    }
}
