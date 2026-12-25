<?php

declare(strict_types=1);

namespace App\Contracts\Facility;

use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;

interface TerminologyContextProviderInterface
{
    public function resolveCurrent(): OrganizationTerminology;

    public function forCarrierId(CarrierId $carrierId): OrganizationTerminology;

    public function forFacilityId(FacilityId $facilityId): OrganizationTerminology;

    public function forCarrierSummary(CarrierSummary $carrier): OrganizationTerminology;

    public function carrierNameForFacilityId(FacilityId $facilityId): ?string;
}
