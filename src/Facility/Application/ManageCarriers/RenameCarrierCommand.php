<?php

declare(strict_types=1);

namespace App\Facility\Application\ManageCarriers;

use App\SharedKernel\Domain\CarrierId;

final readonly class RenameCarrierCommand
{
    public function __construct(
        public CarrierId $carrierId,
        public string $name,
    ) {
    }
}
