<?php

declare(strict_types=1);

namespace App\Contracts\Workspace;

enum DailyDistributionMode: string
{
    case Even = 'even';
    case CustomFixed = 'custom_fixed';
    case CustomFlexiblePool = 'custom_flexible_pool';

    public function label(): string
    {
        return match ($this) {
            self::Even => 'Gleichmaessig auf alle Arbeitstage aufteilen',
            self::CustomFixed => 'Feste Stunden an festen Wochentagen',
            self::CustomFlexiblePool => 'Feste Tagesstunden-Pakete an frei waehlbaren Tagen',
        };
    }
}
