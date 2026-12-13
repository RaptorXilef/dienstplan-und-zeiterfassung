<?php

declare(strict_types=1);

namespace App\Contracts\Workspace;

enum StaffQualification: string
{
    case Fachkraft = 'fachkraft';
    case Ergaenzungskraft = 'ergaenzungskraft';
    case Auszubildender = 'auszubildender';
    case SchuelerPraktikant = 'schueler_praktikant';

    public function label(): string
    {
        return match ($this) {
            self::Fachkraft => 'Fachkraft',
            self::Ergaenzungskraft => 'Ergaenzungskraft',
            self::Auszubildender => 'Auszubildender',
            self::SchuelerPraktikant => 'Schueler/Praktikant',
        };
    }

    public function isQualifiedAdult(bool $isMinor): bool
    {
        if ($isMinor) {
            return false;
        }

        return $this === self::Fachkraft || $this === self::Ergaenzungskraft;
    }
}
