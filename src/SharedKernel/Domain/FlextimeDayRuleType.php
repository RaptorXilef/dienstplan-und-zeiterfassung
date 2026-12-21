<?php

declare(strict_types=1);

namespace App\SharedKernel\Domain;

enum FlextimeDayRuleType: string
{
    case FixedWeekday = 'fixed_weekday';
    case FlexibleChoice = 'flexible_choice';

    public function label(): string
    {
        return match ($this) {
            self::FixedWeekday => 'Fester Wochentag',
            self::FlexibleChoice => 'Flexibel aus Auswahl (Auto-Planer waehlt optimal)',
        };
    }
}
