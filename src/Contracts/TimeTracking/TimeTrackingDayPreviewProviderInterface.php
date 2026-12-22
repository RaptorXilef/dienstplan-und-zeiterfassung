<?php

declare(strict_types=1);

namespace App\Contracts\TimeTracking;

use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;

interface TimeTrackingDayPreviewProviderInterface
{
    public function getOwnDayPreview(
        FacilityId $facilityId,
        StaffId $staffId,
        string $dateIso,
    ): TimeTrackingDayPreview;
}
