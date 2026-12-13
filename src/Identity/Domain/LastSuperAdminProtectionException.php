<?php

declare(strict_types=1);

namespace App\Identity\Domain;

final class LastSuperAdminProtectionException extends \DomainException
{
    public static function cannotModifyLastActiveSuperAdmin(): self
    {
        return new self('Der letzte aktive Superadmin kann nicht deaktiviert, herabgestuft oder geloescht werden.');
    }
}
