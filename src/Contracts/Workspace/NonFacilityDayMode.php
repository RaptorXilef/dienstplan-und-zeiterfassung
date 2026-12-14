<?php

declare(strict_types=1);

namespace App\Contracts\Workspace;

enum NonFacilityDayMode: string
{
    case Fixed = 'fixed';
    case AutoOptimal = 'auto_optimal';
    case AutoFromSelection = 'auto_from_selection';

    public function label(): string
    {
        return match ($this) {
            self::Fixed => 'Fest (feste Wochentage)',
            self::AutoOptimal => 'Automatisch optimal',
            self::AutoFromSelection => 'Automatisch aus Auswahl',
        };
    }
}
