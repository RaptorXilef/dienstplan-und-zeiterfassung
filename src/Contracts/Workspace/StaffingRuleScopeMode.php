<?php

declare(strict_types=1);

namespace App\Contracts\Workspace;

enum StaffingRuleScopeMode: string
{
    case Facility = 'facility';
    case Area = 'area';
    case EachArea = 'each_area';

    public function label(): string
    {
        return match ($this) {
            self::Facility => 'Ganzes Haus',
            self::Area => 'Ein bestimmter Bereich',
            self::EachArea => 'Jeder aktive Bereich einzeln',
        };
    }
}
