<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Application\SelfSickReport;

use App\AbsenceRequests\Domain\SickLeaveType;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\SharedKernel\Domain\FacilityId;

/**
 * Self-service sick report command.
 * Strict DSGVO rule: NO reason, note, or diagnosis field is accepted.
 */
final readonly class SubmitSelfSickReportCommand
{
    public function __construct(
        public FacilityId $facilityId,
        public SickLeaveType $sickLeaveType,
        public string $startDateIso,
        public string $endDateIso,
        public AuthenticatedActorInterface $actor,
    ) {
    }
}
