<?php

declare(strict_types=1);

namespace App\Reporting\Application;

final class YearRolloverConflictException extends \RuntimeException
{
    public static function targetYearAlreadyHasData(int $targetYear): self
    {
        return new self(sprintf('Fuer das Zieljahr %d existieren bereits Arbeitsbereichsdaten. Bitte bestaetigen Sie das Ueberschreiben explizit.', $targetYear));
    }
}
