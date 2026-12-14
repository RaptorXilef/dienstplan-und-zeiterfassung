<?php

declare(strict_types=1);

namespace App\Contracts\TimeTracking;

enum DashboardPunchStatus: string
{
    case NotStarted = 'not_started';
    case Working = 'working';
    case OnBreak = 'on_break';
    case CheckedOut = 'checked_out';

    public function label(): string
    {
        return match ($this) {
            self::NotStarted => 'Noch nicht eingestempelt',
            self::Working => 'Eingestempelt',
            self::OnBreak => 'In Pause',
            self::CheckedOut => 'Ausgestempelt',
        };
    }
}
