<?php

declare(strict_types=1);

namespace App\Identity\Application\SystemOperations;

enum MaintenanceAction: string
{
    case RunMigrations = 'migrations.run';
    case ClearCache = 'cache.clear';
    case RotateEncryptionKey = 'encryption_key.rotate';
    case EncryptLegacyFields = 'encryption.encrypt_legacy';
    case EmergencyBreachReset = 'breach_reset';

    public function label(): string
    {
        return match ($this) {
            self::RunMigrations => 'Datenbank-Migrationen ausfuehren',
            self::ClearCache => 'Anwendungs-Cache leeren',
            self::RotateEncryptionKey => 'Verschluesselungsschluessel rotieren',
            self::EncryptLegacyFields => 'Klartext-Altdaten nachverschluesseln',
            self::EmergencyBreachReset => 'Notfall-MFA-Reset ausfuehren',
        };
    }
}
