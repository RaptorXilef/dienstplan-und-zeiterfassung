<?php

declare(strict_types=1);

namespace App\Contracts\Facility;

enum FacilityStorageMode: string
{
    case Database = 'database';
    case FileZip = 'file_zip';

    public function label(): string
    {
        return match ($this) {
            self::Database => 'Datenbank-Modus',
            self::FileZip => 'Datei-/ZIP-Modus',
        };
    }
}
