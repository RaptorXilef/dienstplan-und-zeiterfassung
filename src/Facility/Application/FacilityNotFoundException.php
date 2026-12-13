<?php

declare(strict_types=1);

namespace App\Facility\Application;

use App\SharedKernel\Domain\FacilityId;

final class FacilityNotFoundException extends \RuntimeException
{
    public static function withId(FacilityId $facilityId): self
    {
        return new self(sprintf('Facility "%s" was not found.', $facilityId->toString()));
    }
}
