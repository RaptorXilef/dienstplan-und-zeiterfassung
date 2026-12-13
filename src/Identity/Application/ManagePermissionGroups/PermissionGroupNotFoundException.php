<?php

declare(strict_types=1);

namespace App\Identity\Application\ManagePermissionGroups;

final class PermissionGroupNotFoundException extends \RuntimeException
{
    public static function withId(string $id): self
    {
        return new self(sprintf('Berechtigungsgruppe "%s" wurde nicht gefunden.', $id));
    }
}
