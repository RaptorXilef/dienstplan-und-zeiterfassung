<?php

declare(strict_types=1);

namespace App\Contracts\Security;

enum UserRole: string
{
    case Admin = 'ROLE_ADMIN';
    case Leitung = 'ROLE_LEITUNG';
    case Planer = 'ROLE_PLANER';
    case Mitarbeiter = 'ROLE_MITARBEITER';

    public function label(): string
    {
        return match ($this) {
            self::Admin => 'System-Admin',
            self::Leitung => 'Leitung',
            self::Planer => 'Dienstplaner',
            self::Mitarbeiter => 'Mitarbeiter',
        };
    }

    public function isFacilityScoped(): bool
    {
        return $this !== self::Admin;
    }

    /**
     * @return list<self>
     */
    public static function facilityScopedCases(): array
    {
        return [
            self::Leitung,
            self::Planer,
            self::Mitarbeiter,
        ];
    }
}
