<?php

declare(strict_types=1);

namespace App\Contracts\Facility;

use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;

interface TenantMailFallbackPolicyUpdaterInterface
{
    public function updateCarrierSystemMailFallback(CarrierId $carrierId, bool $allowed): bool;

    public function updateStandaloneFacilitySystemMailFallback(FacilityId $facilityId, bool $allowed): bool;
}
