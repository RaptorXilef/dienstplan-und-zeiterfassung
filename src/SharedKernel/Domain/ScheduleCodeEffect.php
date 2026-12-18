<?php

declare(strict_types=1);

namespace App\SharedKernel\Domain;

enum ScheduleCodeEffect: string
{
    case HintOnly = 'hint_only';
    case PaidNeutralDay = 'paid_neutral_day';
    case PartialPaidAbsence = 'partial_paid_absence';
    case TargetReduction = 'target_reduction';
    case NoBreakOverride = 'no_break_override';

    public function label(): string
    {
        return match ($this) {
            self::HintOnly => 'Keine Rechenwirkung (nur Hinweis / Badge)',
            self::PaidNeutralDay => 'Bezahlter Tag (Mehrzeit +/- 0, z. B. Fortbildung, Urlaub, Krank)',
            self::PartialPaidAbsence => 'Anteilige Abwesenheit (z. B. 0,5 Tag - Anteil wird als Ist gutgeschrieben)',
            self::TargetReduction => 'Soll-Reduktion / Freier Tag (reduziert Wochenarbeitstage wie Frei/Schule)',
            self::NoBreakOverride => 'Ohne automatischen Pausenabzug (wie ohnePause / oP)',
        };
    }

    public function shortLabel(): string
    {
        return match ($this) {
            self::HintOnly => 'Nur Hinweis',
            self::PaidNeutralDay => 'Bezahlt (+/- 0)',
            self::PartialPaidAbsence => 'Anteilig bezahlt',
            self::TargetReduction => 'Soll-Reduktion',
            self::NoBreakOverride => 'Ohne Pausenabzug',
        };
    }
}
