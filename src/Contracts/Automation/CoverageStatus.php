<?php

declare(strict_types=1);

namespace App\Contracts\Automation;

enum CoverageStatus: string
{
    case Optimal = 'optimal';
    case BelowIdeal = 'below_ideal';
    case Violation = 'violation';
    case HolidaySkipped = 'holiday_skipped';

    public function label(): string
    {
        return match ($this) {
            self::Optimal => 'Optimal',
            self::BelowIdeal => 'Unter Ideal',
            self::Violation => 'Verstoss',
            self::HolidaySkipped => 'Feiertag / Frei',
        };
    }
}
