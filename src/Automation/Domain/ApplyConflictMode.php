<?php

declare(strict_types=1);

namespace App\Automation\Domain;

enum ApplyConflictMode: string
{
    case PreserveAbsencesAndExisting = 'preserve_absences_and_existing';
    case PreserveAbsencesOnly = 'preserve_absences_only';

    public function label(): string
    {
        return match ($this) {
            self::PreserveAbsencesAndExisting => 'Abwesenheiten und bestehende Schichten erhalten (sicher)',
            self::PreserveAbsencesOnly => 'Nur Abwesenheiten/Feiertage schuetzen (bestehende Schichten ueberschreiben)',
        };
    }
}
