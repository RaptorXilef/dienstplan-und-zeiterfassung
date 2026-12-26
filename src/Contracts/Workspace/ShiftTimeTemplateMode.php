<?php

declare(strict_types=1);

namespace App\Contracts\Workspace;

enum ShiftTimeTemplateMode: string
{
    case StartOnly = 'start_only';
    case EndOnly = 'end_only';
    case FixedRange = 'fixed_range';

    public function label(): string
    {
        return match ($this) {
            self::StartOnly => 'Nur Startzeit',
            self::EndOnly => 'Nur Endzeit',
            self::FixedRange => 'Fester Zeitraum',
        };
    }
}
