<?php

declare(strict_types=1);

namespace App\Contracts\Facility;

enum FacilityType: string
{
    case Kita = 'kita';
    case Hort = 'hort';
    case School = 'school';

    public function label(): string
    {
        return match ($this) {
            self::Kita => 'Kita',
            self::Hort => 'Hort',
            self::School => 'Schule',
        };
    }
}
