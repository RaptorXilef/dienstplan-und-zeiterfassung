<?php

declare(strict_types=1);

namespace App\TimeTracking\Domain;

enum BillingTimeChoice: string
{
    case Planned = 'planned';
    case Physical = 'physical';

    public function label(): string
    {
        return match ($this) {
            self::Planned => 'Geplante Zeit',
            self::Physical => 'Tatsaechliche Stempelzeit',
        };
    }
}
