<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Domain;

enum RemoteWorkRequestStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Rejected = 'rejected';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Offen (wartet auf Leitung)',
            self::Approved => 'Freigeschaltet',
            self::Rejected => 'Abgelehnt',
        };
    }
}
