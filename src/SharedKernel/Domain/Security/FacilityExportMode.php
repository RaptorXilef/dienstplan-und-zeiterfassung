<?php

declare(strict_types=1);

namespace App\SharedKernel\Domain\Security;

enum FacilityExportMode: string
{
    case FullFacility = 'full_facility';
    case SingleEmployee = 'single_employee';
    case AnnualSummaries = 'annual_summaries';

    public function label(): string
    {
        return match ($this) {
            self::FullFacility => 'Gesamtpaket Einrichtung (Vollstaendiges Backup)',
            self::SingleEmployee => 'Einzelner Mitarbeiter (Zeitraum von-bis, DSGVO Art. 15/20)',
            self::AnnualSummaries => 'Jahreszusammenfassungen (gewaehlte Jahre/Perioden)',
        };
    }

    public function filenameSuffix(): string
    {
        return match ($this) {
            self::FullFacility => 'gesamtpaket',
            self::SingleEmployee => 'dsgvo-mitarbeiter',
            self::AnnualSummaries => 'jahreszusammenfassungen',
        };
    }

    public function requiresOneTimePassword(): bool
    {
        return $this === self::SingleEmployee;
    }
}
