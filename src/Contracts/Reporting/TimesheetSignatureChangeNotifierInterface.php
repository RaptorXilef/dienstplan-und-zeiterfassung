<?php

declare(strict_types=1);

namespace App\Contracts\Reporting;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;

interface TimesheetSignatureChangeNotifierInterface
{
    /**
     * Records an audit event if an active (non-superseded) EES signature exists for the modified month
     * or any subsequent signed month within the same annual period whose carryover is affected.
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

    /**
     * Records an audit event for all active (non-superseded) EES signatures of a staff member
     * when master data affecting timesheet snapshots (e.g. name, contract, carryover, exit date) changes.
     *
     * @param array<string, mixed> $metadata
     */
    public function notifyStaffSignedMonthsChanged(
        FacilityId $facilityId,
        StaffId $staffId,
        string $source,
        ?AuthenticatedActorInterface $actor = null,
        array $metadata = [],
    ): void;

    /**
     * Records an audit event for all active (non-superseded) EES signatures of a facility
     * when facility-wide rules (e.g. facility name, break mode, schedule codes) change.
     *
     * @param array<string, mixed> $metadata
     */
    public function notifyFacilitySignedMonthsChanged(
        FacilityId $facilityId,
        string $source,
        ?AuthenticatedActorInterface $actor = null,
        array $metadata = [],
    ): void;
}
