<?php

declare(strict_types=1);

namespace App\Contracts\Security;

use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;

final readonly class FacilityAccessSubject
{
    public function __construct(
        public FacilityId $facilityId,
        public ?AreaId $areaId = null,
        public ?StaffId $staffId = null,
    ) {
    }

    public static function forFacility(FacilityId $facilityId): self
    {
        return new self($facilityId);
    }

    public static function forArea(FacilityId $facilityId, AreaId $areaId): self
    {
        return new self($facilityId, $areaId);
    }

    public static function forEmployee(FacilityId $facilityId, StaffId $staffId, ?AreaId $areaId = null): self
    {
        return new self($facilityId, $areaId, $staffId);
    }
}
