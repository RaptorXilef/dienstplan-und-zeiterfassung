<?php

declare(strict_types=1);

namespace App\Reporting\Domain;

enum TimesheetSignatureStatus: string
{
    case Unsigned = 'unsigned';
    case Valid = 'valid';
    case ChangedAfterSignature = 'changed_after_signature';

    public function label(): string
    {
        return match ($this) {
            self::Unsigned => 'Offen (nicht unterschrieben)',
            self::Valid => 'Elektronisch unterschrieben (EES)',
            self::ChangedAfterSignature => 'Nach Unterschrift geaendert',
        };
    }

    public function shortLabel(): string
    {
        return match ($this) {
            self::Unsigned => 'Offen',
            self::Valid => 'Unterschrieben',
            self::ChangedAfterSignature => 'Nach Unterschrift geaendert',
        };
    }
}
