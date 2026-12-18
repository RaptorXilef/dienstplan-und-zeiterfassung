<?php

declare(strict_types=1);

namespace App\SharedKernel\Domain;

enum ScheduleCodeCounter: string
{
    case None = 'none';
    case Urlaub = 'urlaub';
    case Azv = 'azv';
    case Rt = 'rt';
    case Krank = 'k';
    case KindKrank = 'kk';
    case KrankArbeit = 'ka';
    case KrankOhneAttest = 'ko';
    case Bildungsurlaub = 'bu';

    public function label(): string
    {
        return match ($this) {
            self::None => 'Kein Konto / Zaehler',
            self::Urlaub => 'Urlaubskonto (Abzug von Urlaubstagen)',
            self::Azv => 'AZV-Konto (Abzug von AZV-Tagen)',
            self::Rt => 'Regenerationstage (Abzug von RT)',
            self::Krank => 'Jahreszaehler K (Krankheit)',
            self::KindKrank => 'Jahreszaehler KK (Kind krank)',
            self::KrankArbeit => 'Jahreszaehler KA (Krank mit Attest)',
            self::KrankOhneAttest => 'Jahreszaehler KO (Karenztag / Krank ohne Attest)',
            self::Bildungsurlaub => 'Jahreszaehler BU (Bildungsurlaub)',
        };
    }

    public function shortLabel(): string
    {
        return match ($this) {
            self::None => 'Keiner',
            self::Urlaub => 'Urlaub',
            self::Azv => 'AZV',
            self::Rt => 'RT',
            self::Krank => 'K',
            self::KindKrank => 'KK',
            self::KrankArbeit => 'KA',
            self::KrankOhneAttest => 'KO',
            self::Bildungsurlaub => 'BU',
        };
    }

    public function isRollingAccount(): bool
    {
        return match ($this) {
            self::Urlaub, self::Azv, self::Rt => true,
            default => false,
        };
    }

    public function isAnnualCounter(): bool
    {
        return match ($this) {
            self::Krank,
            self::KindKrank,
            self::KrankArbeit,
            self::KrankOhneAttest,
            self::Bildungsurlaub => true,
            default => false,
        };
    }

    public function isSickCounter(): bool
    {
        return match ($this) {
            self::Krank,
            self::KindKrank,
            self::KrankArbeit,
            self::KrankOhneAttest => true,
            default => false,
        };
    }
}
