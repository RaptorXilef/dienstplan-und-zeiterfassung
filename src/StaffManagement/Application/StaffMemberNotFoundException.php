<?php

declare(strict_types=1);

namespace App\StaffManagement\Application;

use App\SharedKernel\Domain\StaffId;

final class StaffMemberNotFoundException extends \RuntimeException
{
    public static function withId(StaffId $staffId): self
    {
        return new self(sprintf('Mitarbeiter mit ID "%s" wurde nicht gefunden.', $staffId->toString()));
    }
}
