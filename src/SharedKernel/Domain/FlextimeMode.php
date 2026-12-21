<?php

declare(strict_types=1);

namespace App\SharedKernel\Domain;

enum FlextimeMode: string
{
    case FixedSchedule = 'fixed_schedule';
    case FullFlextime = 'full_flextime';
    case HybridFlextime = 'hybrid_flextime';

    public function label(): string
    {
        return match ($this) {
            self::FixedSchedule => 'Fester Dienstplan (Standard)',
            self::FullFlextime => 'Reine Gleitzeit (ohne festen Dienstplan)',
            self::HybridFlextime => 'Hybrid / Teil-Gleitzeit (feste Schichten + Gleitzeittage)',
        };
    }

    public function shortLabel(): string
    {
        return match ($this) {
            self::FixedSchedule => 'Fester Dienstplan',
            self::FullFlextime => 'Gleitzeit',
            self::HybridFlextime => 'Hybrid-Gleitzeit',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::FixedSchedule => 'Alle Arbeitstage werden regulaer ueber feste Schichtzeiten im Dienstplan geplant.',
            self::FullFlextime => 'Keine festen Dienstzeiten in Kita-Gruppen (z. B. Leitung, Traeger, Buero, IT). Das Tages-Soll kommt aus den Vertragsstunden, Ist-Zeiten werden ueber die Stempeluhr abgerechnet.',
            self::HybridFlextime => 'Kombiniert feste Kita-Schichten mit 1 bis 5 konfigurierbaren Gleitzeittagen (feste Wochentage oder optimal durch den Auto-Planer gewaehlt).',
        };
    }
}
