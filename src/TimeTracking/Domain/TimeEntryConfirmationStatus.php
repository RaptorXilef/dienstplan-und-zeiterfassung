<?php

declare(strict_types=1);

namespace App\TimeTracking\Domain;

enum TimeEntryConfirmationStatus: string
{
    case NotModified = 'not_modified';
    case PendingEmployeeConfirmation = 'pending_employee_confirmation';
    case ConfirmedByEmployee = 'confirmed_by_employee';
    case DisputedByEmployee = 'disputed_by_employee';

    public function label(): string
    {
        return match ($this) {
            self::NotModified => 'Unveraendert',
            self::PendingEmployeeConfirmation => 'Bestaetigung ausstehend',
            self::ConfirmedByEmployee => 'Vom Mitarbeiter bestaetigt',
            self::DisputedByEmployee => 'Rueckfrage / Einspruch',
        };
    }
}
