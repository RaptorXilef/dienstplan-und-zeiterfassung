<?php

declare(strict_types=1);

namespace App\TimeTracking\Domain;

enum PunchSessionStatus: string
{
    case NotStarted = 'not_started';
    case Working = 'working';
    case OnBreak = 'on_break';
    case CheckedOut = 'checked_out';

    public function label(): string
    {
        return match ($this) {
            self::NotStarted => 'Nicht eingestempelt',
            self::Working => 'Anwesend (arbeitet)',
            self::OnBreak => 'In Pause',
            self::CheckedOut => 'Ausgestempelt',
        };
    }
}
