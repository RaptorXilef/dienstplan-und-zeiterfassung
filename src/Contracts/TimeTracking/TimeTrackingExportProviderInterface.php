<?php

declare(strict_types=1);

namespace App\Contracts\TimeTracking;

use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;

interface TimeTrackingExportProviderInterface
{
    /**
     * Returns strictly facility-scoped (and optionally single-employee + date-range scoped)
     * time tracking data ready for JSON serialization in encrypted facility exports.
     *
     * @return array{
     *     time_records: list<array<string, mixed>>,
     *     revisions: list<array<string, mixed>>,
     *     monthly_confirmations: list<array<string, mixed>>,
     * }
     */
    public function exportForFacility(
        FacilityId $facilityId,
        ?StaffId $staffId = null,
        ?string $fromDateIso = null,
        ?string $toDateIso = null,
    ): array;
}
