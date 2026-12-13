<?php

declare(strict_types=1);

namespace App\Contracts\Facility;

enum BreakCalculationSetting: string
{
    case MinuteExact = 'minute_exact';
    case FullDeduction = 'full_deduction';

    public function label(): string
    {
        return match ($this) {
            self::MinuteExact => 'Minutengenau (gesetzliche Stufen)',
            self::FullDeduction => 'Voller Pausenabzug',
        };
    }
}
