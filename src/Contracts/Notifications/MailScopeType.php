<?php

declare(strict_types=1);

namespace App\Contracts\Notifications;

enum MailScopeType: string
{
    case GlobalFallback = 'global_fallback';
    case Carrier = 'carrier';
    case Facility = 'facility';

    public function label(): string
    {
        return match ($this) {
            self::GlobalFallback => 'Globaler System-Fallback',
            self::Carrier => 'Traeger',
            self::Facility => 'Einrichtung',
        };
    }

    public static function buildScopeKey(self $scopeType, ?string $targetId = null): string
    {
        return match ($scopeType) {
            self::GlobalFallback => 'global',
            self::Carrier => 'carrier:'.trim((string) $targetId),
            self::Facility => 'facility:'.trim((string) $targetId),
        };
    }
}
