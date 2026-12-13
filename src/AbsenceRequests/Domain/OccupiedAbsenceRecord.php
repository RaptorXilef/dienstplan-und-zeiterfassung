<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Domain;

use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\StaffId;

final readonly class OccupiedAbsenceRecord
{
    public function __construct(
        public string $dateIso,
        public StaffId $staffId,
        public ?AreaId $areaId,
    ) {
    }
}
