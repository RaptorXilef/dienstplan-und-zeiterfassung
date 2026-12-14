<?php

declare(strict_types=1);

namespace App\Contracts\Workspace;

enum NonFacilityDayKind: string
{
    case Frei = 'frei';
    case ExternalWorkDay = 'external_work_day';

    public function label(): string
    {
        return match ($this) {
            self::Frei => 'Frei (kein Arbeitstag, 0 h)',
            self::ExternalWorkDay => 'Externer / sonstiger Arbeitstag (z. B. IT-Tag)',
        };
    }
}
