<?php

declare(strict_types=1);

namespace App\SharedKernel\Domain\Security;

enum ExportPasswordSource: string
{
    case OneTime = 'one_time';
    case FacilityOverride = 'facility_override';
    case CarrierDefault = 'carrier_default';

    public function label(): string
    {
        return match ($this) {
            self::OneTime => 'Einmal-Passwort',
            self::FacilityOverride => 'Einrichtungs-Passwort',
            self::CarrierDefault => 'Traeger-Standard-Passwort',
        };
    }
}
