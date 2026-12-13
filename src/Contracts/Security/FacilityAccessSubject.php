<?php

declare(strict_types=1);

namespace App\Contracts\Security;

use App\Contracts\Facility\FacilitySummary;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;

final readonly class FacilityAccessSubject
{
    public function __construct(
        public FacilityId $facilityId,
        public ?AreaId $areaId = null,
        public ?StaffId $staffId = null,
        public ?CarrierId $carrierId = null,
    ) {
    }

    public static function forFacility(FacilityId $facilityId, ?CarrierId $carrierId = null): self
    {
        return new self($facilityId, null, null, $carrierId);
    }

    public static function forArea(FacilityId $facilityId, AreaId $areaId, ?CarrierId $carrierId = null): self
    {
        return new self($facilityId, $areaId, null, $carrierId);
    }

    public static function forEmployee(
        FacilityId $facilityId,
        StaffId $staffId,
        ?AreaId $areaId = null,
        ?CarrierId $carrierId = null,
    ): self {
        return new self($facilityId, $areaId, $staffId, $carrierId);
    }

    public static function fromSummary(
        FacilitySummary $summary,
        ?AreaId $areaId = null,
        ?StaffId $staffId = null,
    ): self {
        return new self($summary->id, $areaId, $staffId, $summary->carrierId);
    }
}
