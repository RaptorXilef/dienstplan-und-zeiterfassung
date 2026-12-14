<?php

declare(strict_types=1);

namespace App\Contracts\Facility;

enum FacilityType: string
{
    case Kita = 'kita';
    case Hort = 'hort';
    case School = 'school';

    public function label(): string
    {
        return match ($this) {
            self::Kita => 'Kita',
            self::Hort => 'Hort',
            self::School => 'Schule',
        };
    }

    public static function normalizeCode(self|string $type): string
    {
        $raw = $type instanceof self ? $type->value : $type;
        $normalized = strtolower(trim($raw));

        if ($normalized === self::School->value) {
            return 'schule';
        }

        return $normalized;
    }

    public static function fallbackLabel(string $code): string
    {
        return match (self::normalizeCode($code)) {
            'kita' => 'Kindertagesstaette',
            'hort' => 'Hort',
            'schule' => 'Schule',
            default => ucfirst(str_replace(['_', '-'], ' ', trim($code))),
        };
    }
}
