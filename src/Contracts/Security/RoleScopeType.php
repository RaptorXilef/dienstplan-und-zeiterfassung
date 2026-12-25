<?php

declare(strict_types=1);

namespace App\Contracts\Security;

enum RoleScopeType: string
{
    case Global = 'global';
    case Carrier = 'carrier';
    case Regional = 'regional';
    case Facility = 'facility';
    case Self = 'self';

    public function label(): string
    {
        return match ($this) {
            self::Global => 'Global',
            self::Carrier => 'Traeger',
            self::Regional => 'Regionalleitung',
            self::Facility => 'Einrichtung',
            self::Self => 'Eigene Daten',
        };
    }
}
