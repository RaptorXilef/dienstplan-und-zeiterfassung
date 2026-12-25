<?php

declare(strict_types=1);

namespace App\Contracts\Facility;

enum BrandLogoPlacementOrder: string
{
    case CarrierLeft = 'carrier_left';
    case FacilityLeft = 'facility_left';

    public function label(): string
    {
        return match ($this) {
            self::CarrierLeft => 'Organisationslogo links, Einrichtungslogo rechts',
            self::FacilityLeft => 'Einrichtungslogo links, Organisationslogo rechts',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::CarrierLeft => 'Zeigt bei zwei vorhandenen Logos das Logo der Organisation auf der linken und das optionale Logo der Einrichtung auf der rechten Seite.',
            self::FacilityLeft => 'Zeigt bei zwei vorhandenen Logos das optionale Logo der Einrichtung auf der linken und das Logo der Organisation auf der rechten Seite.',
        };
    }
}
