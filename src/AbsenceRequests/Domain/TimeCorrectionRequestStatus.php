<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Domain;

enum TimeCorrectionRequestStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Rejected = 'rejected';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Offen',
            self::Approved => 'Genehmigt',
            self::Rejected => 'Abgelehnt',
        };
    }
}
