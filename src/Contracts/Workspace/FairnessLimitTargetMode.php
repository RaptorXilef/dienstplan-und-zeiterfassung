<?php

declare(strict_types=1);

namespace App\Contracts\Workspace;

enum FairnessLimitTargetMode: string
{
    case ShiftType = 'shift_type';
    case ManualRange = 'manual_range';

    public function label(): string
    {
        return match ($this) {
            self::ShiftType => 'Schichttyp',
            self::ManualRange => 'Manuelle Zeitspanne',
        };
    }
}
