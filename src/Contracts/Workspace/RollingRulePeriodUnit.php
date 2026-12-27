<?php

declare(strict_types=1);

namespace App\Contracts\Workspace;

enum RollingRulePeriodUnit: string
{
    case Days = 'days';
    case Weeks = 'weeks';
    case Months = 'months';

    public function maxValue(): int
    {
        return match ($this) {
            self::Days => 365,
            self::Weeks => 52,
            self::Months => 12,
        };
    }

    public function labelFor(int $value): string
    {
        return match ($this) {
            self::Days => $value === 1 ? 'Tag' : 'Tage',
            self::Weeks => $value === 1 ? 'Woche' : 'Wochen',
            self::Months => $value === 1 ? 'Monat' : 'Monate',
        };
    }

    public function pluralLabel(): string
    {
        return match ($this) {
            self::Days => 'Tage',
            self::Weeks => 'Wochen',
            self::Months => 'Monate',
        };
    }
}
