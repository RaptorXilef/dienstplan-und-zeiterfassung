<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Domain;

enum AbsenceRequestStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';
    case CancellationRequested = 'cancellation_requested';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Offen (Pruefung ausstehend)',
            self::Approved => 'Genehmigt',
            self::Rejected => 'Abgelehnt',
            self::Cancelled => 'Zurueckgezogen',
            self::CancellationRequested => 'Ruecknahme angefragt',
        };
    }
}
