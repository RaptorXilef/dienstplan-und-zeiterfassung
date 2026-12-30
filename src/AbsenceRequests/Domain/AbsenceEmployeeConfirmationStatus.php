<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Domain;

enum AbsenceEmployeeConfirmationStatus: string
{
    case NotRequired = 'not_required';
    case Pending = 'pending';
    case Confirmed = 'confirmed';
    case Disputed = 'disputed';

    public function label(): string
    {
        return match ($this) {
            self::NotRequired => 'Keine Bestaetigung erforderlich',
            self::Pending => 'Bestaetigung ausstehend',
            self::Confirmed => 'Bestaetigt',
            self::Disputed => 'Rueckfrage offen',
        };
    }

    public function requiresAction(): bool
    {
        return $this === self::Pending || $this === self::Disputed;
    }
}
