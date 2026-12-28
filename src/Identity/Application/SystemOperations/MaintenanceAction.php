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
    case RunAccountRetention = 'account_retention.run';
}
