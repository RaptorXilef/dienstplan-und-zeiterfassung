<?php

declare(strict_types=1);

namespace App\Reporting\Application;

use App\SharedKernel\Domain\FacilityId;

final class ReportingFacilityNotFoundException extends \RuntimeException
{
    public static function forId(FacilityId $facilityId): self
    {
        return new self(sprintf('Einrichtung "%s" wurde nicht gefunden.', $facilityId->toString()));
    }
}
