<?php

declare(strict_types=1);

namespace App\SharedKernel\Domain;

enum ScheduleCodeOrigin: string
{
    case SystemDefault = 'system_default';
    case Carrier = 'carrier';
    case Facility = 'facility';

    public function label(): string
    {
        return match ($this) {
            self::SystemDefault => 'System-Standard',
            self::Carrier => 'Vom Traeger vorgegeben',
            self::Facility => 'Eigene Einrichtungs-Vorlage',
        };
    }
}
