<?php

declare(strict_types=1);

namespace App\Facility\Application\ManageCarriers;

use App\SharedKernel\Domain\CarrierId;

final class CarrierNotFoundException extends \RuntimeException
{
    public static function withId(CarrierId $carrierId): self
    {
        return new self(sprintf('Traeger "%s" wurde nicht gefunden.', $carrierId->toString()));
    }
}
