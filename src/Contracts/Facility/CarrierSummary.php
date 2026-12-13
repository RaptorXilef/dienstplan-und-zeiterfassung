<?php

declare(strict_types=1);

namespace App\Contracts\Facility;

use App\SharedKernel\Domain\CarrierId;

final readonly class CarrierSummary
{
    public function __construct(
        public CarrierId $id,
        public string $name,
    ) {
    }
}
