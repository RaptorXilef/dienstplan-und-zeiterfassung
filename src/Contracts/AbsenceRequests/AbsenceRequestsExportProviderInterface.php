<?php

declare(strict_types=1);

namespace App\Contracts\AbsenceRequests;

use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;

interface AbsenceRequestsExportProviderInterface
{
    /**
     * Returns strictly facility-scoped (and optionally single-employee + date-range scoped)
     * absence requests, sick leaves, time correction requests, and (for full facility) quota rules.
     *
     * @return array{
     *     absence_requests: list<array<string, mixed>>,
     *     sick_leaves: list<array<string, mixed>>,
     *     time_correction_requests: list<array<string, mixed>>,
     *     remote_work_requests: list<array<string, mixed>>,
     *     quota_rules?: list<array<string, mixed>>,
     * }
     */
    public function exportForFacility(
        FacilityId $facilityId,
        ?StaffId $staffId = null,
        ?string $fromDateIso = null,
        ?string $toDateIso = null,
    ): array;
}
