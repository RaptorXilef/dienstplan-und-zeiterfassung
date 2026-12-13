<?php

declare(strict_types=1);

namespace App\Identity\Application\SystemOperations;

enum DeployMaintenanceMode: string
{
    case StatusPreview = 'status_preview';
    case MigrateAndClearCache = 'migrate_and_clear_cache';
    case ClearCacheOnly = 'clear_cache_only';

    public function label(): string
    {
        return match ($this) {
            self::StatusPreview => 'Status-Vorschau',
            self::MigrateAndClearCache => 'Migrationen ausfuehren & Cache leeren',
            self::ClearCacheOnly => 'Nur App-Cache leeren',
        };
    }
}
