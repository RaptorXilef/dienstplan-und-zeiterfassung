<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Domain;

enum SickLeaveType: string
{
    case Krank = 'Krank';
    case KrankMitAttest = 'Krank mit Attest';
    case Kindkrank = 'Kindkrank';
    case Karenztag = 'Karenztag';

    public function label(): string
    {
        return $this->value;
    }

    public function shortBadgePrefix(): string
    {
        return match ($this) {
            self::Krank => 'Krank',
            self::KrankMitAttest => 'Attest',
            self::Kindkrank => 'Kindkrank',
            self::Karenztag => 'Karenztag',
        };
    }
}
