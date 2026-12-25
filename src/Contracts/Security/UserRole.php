<?php

declare(strict_types=1);

namespace App\Contracts\Security;

enum UserRole: string
{
    case SuperAdmin = 'ROLE_SUPER_ADMIN';
    case Admin = 'ROLE_ADMIN';
    case Carrier = 'ROLE_CARRIER';
    case RegionalLead = 'ROLE_REGIONAL_LEAD';
    case Leitung = 'ROLE_LEITUNG';
    case Planer = 'ROLE_PLANER';
    case Mitarbeiter = 'ROLE_MITARBEITER';

    public function rank(): int
    {
        return match ($this) {
            self::SuperAdmin => 100,
            self::Admin => 80,
            self::Carrier => 60,
            self::RegionalLead => 50,
            self::Leitung => 40,
            self::Planer => 20,
            self::Mitarbeiter => 10,
        };
    }

    public function scopeType(): RoleScopeType
    {
        return match ($this) {
            self::SuperAdmin, self::Admin => RoleScopeType::Global,
            self::Carrier => RoleScopeType::Carrier,
            self::RegionalLead => RoleScopeType::Regional,
            self::Leitung, self::Planer => RoleScopeType::Facility,
            self::Mitarbeiter => RoleScopeType::Self,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::SuperAdmin => 'Superadmin',
            self::Admin => 'System-Admin',
            self::Carrier => 'Traeger',
            self::RegionalLead => 'Regionalleitung',
            self::Leitung => 'Einrichtungsleitung',
            self::Planer => 'Dienstplaner',
            self::Mitarbeiter => 'Mitarbeiter',
        };
    }

    public function isGlobal(): bool
    {
        return $this->scopeType() === RoleScopeType::Global;
    }

    public function isCarrierScoped(): bool
    {
        return $this->scopeType() === RoleScopeType::Carrier;
    }

    public function isRegionalScoped(): bool
    {
        return $this->scopeType() === RoleScopeType::Regional;
    }

    public function isFacilityScoped(): bool
    {
        return in_array($this, [self::Leitung, self::Planer, self::Mitarbeiter], true);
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

    /**
     * @param list<string> $roleStrings
     */
    public static function highestFromStrings(array $roleStrings): self
    {
        $highest = null;
        foreach ($roleStrings as $roleString) {
            $parsed = self::tryFrom($roleString);
            if ($parsed === null) {
                continue;
            }

            if ($highest === null || $parsed->rank() > $highest->rank()) {
                $highest = $parsed;
            }
        }

        return $highest ?? self::Mitarbeiter;
    }
}
