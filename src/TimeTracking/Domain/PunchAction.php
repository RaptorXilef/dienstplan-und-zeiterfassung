<?php

declare(strict_types=1);

namespace App\TimeTracking\Domain;

enum PunchAction: string
{
    case CheckIn = 'check_in';
    case StartBreak = 'start_break';
    case EndBreak = 'end_break';
    case CheckOut = 'check_out';

    public function label(): string
    {
        return match ($this) {
            self::CheckIn => 'Einchecken',
            self::StartBreak => 'Pause starten',
            self::EndBreak => 'Pause beenden',
            self::CheckOut => 'Auschecken',
        };
    }
}
