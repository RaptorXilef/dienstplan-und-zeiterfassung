<?php

declare(strict_types=1);

namespace App\Facility\Application\ManageCarriers;

final readonly class CreateCarrierCommand
{
    public function __construct(
        public string $name,
    ) {
    }
}
