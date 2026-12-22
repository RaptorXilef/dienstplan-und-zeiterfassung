<?php

declare(strict_types=1);

namespace App\TimeTracking\Domain;

enum ManagementAlertType: string
{
    case BreakWarningFrequency = 'break_warning_frequency';
    case SpontaneousOvertimeVolume = 'spontaneous_overtime_volume';
    case RestPeriodViolation = 'rest_period_violation';

    public function label(): string
    {
        return match ($this) {
            self::BreakWarningFrequency => 'Haeufung von Pausen-Hinweisen',
            self::SpontaneousOvertimeVolume => 'Haeufung spontaner Mehrzeit',
            self::RestPeriodViolation => 'Ruhezeit unterschritten (ArbZG/JArbSchG)',
        };
    }
}
