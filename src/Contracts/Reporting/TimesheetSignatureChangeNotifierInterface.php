<?php

declare(strict_types=1);

namespace App\Contracts\Reporting;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;

interface TimesheetSignatureChangeNotifierInterface
{
    /**
     * Records an audit event if an active (non-superseded) EES signature exists for the modified month.
     * Must never overwrite or delete the existing signature row.
     *
     * @param array<string, mixed> $metadata
     */
    public function notifyMonthDataChanged(
        FacilityId $facilityId,
        StaffId $staffId,
        int $year,
        int $month,
        string $source,
        ?AuthenticatedActorInterface $actor = null,
        array $metadata = [],
    ): void;
}
