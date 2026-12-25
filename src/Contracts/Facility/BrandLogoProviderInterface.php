<?php

declare(strict_types=1);

namespace App\Contracts\Facility;

use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;

interface BrandLogoProviderInterface
{
    public function forFacilityId(FacilityId $facilityId, bool $includeDataUri = false): BrandLogoContext;

    public function forCarrierId(CarrierId $carrierId, bool $includeDataUri = false): BrandLogoContext;

    public function resolveCurrent(bool $includeDataUri = false): BrandLogoContext;
}
