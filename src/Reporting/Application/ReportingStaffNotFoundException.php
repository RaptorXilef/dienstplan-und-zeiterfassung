<?php

declare(strict_types=1);

namespace App\Reporting\Application;

use App\SharedKernel\Domain\StaffId;

final class ReportingStaffNotFoundException extends \RuntimeException
{
    public static function forId(StaffId $staffId): self
    {
        return new self(sprintf('Mitarbeiter "%s" wurde im Arbeitsbereich nicht gefunden.', $staffId->toString()));
    }
}
