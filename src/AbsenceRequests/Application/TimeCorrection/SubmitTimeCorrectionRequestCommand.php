<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Application\TimeCorrection;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\SharedKernel\Domain\FacilityId;

final readonly class SubmitTimeCorrectionRequestCommand
{
    public function __construct(
        public FacilityId $facilityId,
        public string $workDateIso,
        public string $proposedStartTime,
        public string $proposedEndTime,
        public int $proposedBreakMinutes,
        public string $reason,
        public AuthenticatedActorInterface $actor,
        public bool $proposedEndsNextDay = false,
    ) {
    }
}
