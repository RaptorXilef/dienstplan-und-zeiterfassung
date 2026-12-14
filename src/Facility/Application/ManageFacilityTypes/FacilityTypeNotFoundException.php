<?php

declare(strict_types=1);

namespace App\Facility\Application\ManageFacilityTypes;

final class FacilityTypeNotFoundException extends \RuntimeException
{
    public static function withId(string $id): self
    {
        return new self(sprintf('Einrichtungstyp "%s" wurde nicht gefunden.', $id));
    }
}
