<?php

declare(strict_types=1);

namespace App\Contracts\Facility;

use App\SharedKernel\Domain\CarrierId;

interface CarrierDirectoryInterface
{
    public function findById(CarrierId $carrierId): ?CarrierSummary;

    /**
     * @return list<CarrierSummary>
     */
    public function findAllSummaries(): array;
}
