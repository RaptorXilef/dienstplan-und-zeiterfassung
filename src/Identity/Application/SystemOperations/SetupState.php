<?php

declare(strict_types=1);

namespace App\Identity\Application\SystemOperations;

enum SetupState: string
{
    case DatabaseUnreachable = 'database_unreachable';
    case TablesMissing = 'tables_missing';
    case NoSuperAdmin = 'no_super_admin';
    case Initialized = 'initialized';

    public function label(): string
    {
        return match ($this) {
            self::DatabaseUnreachable => 'Datenbank nicht erreichbar',
            self::TablesMissing => 'Datenbank-Tabellen fehlen',
            self::NoSuperAdmin => 'Kein aktiver Superadmin vorhanden',
            self::Initialized => 'Initialisiert',
        };
    }
}
