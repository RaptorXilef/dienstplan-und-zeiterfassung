<?php

declare(strict_types=1);

namespace App\Contracts\Facility;

enum OvertimeCalculationSource: string
{
    case Schedule = 'schedule';
    case TrackedTime = 'tracked_time';

    public function label(): string
    {
        return match ($this) {
            self::Schedule => 'Geplante Dienstzeiten (Dienstplan)',
            self::TrackedTime => 'Gestempelte Ist-Zeiten (Stempeluhr)',
        };
    }
}
