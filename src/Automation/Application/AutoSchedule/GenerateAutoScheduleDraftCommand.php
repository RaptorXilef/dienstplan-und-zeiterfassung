<?php

declare(strict_types=1);

namespace App\Automation\Application\AutoSchedule;

use App\Automation\Domain\ApplyConflictMode;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\SharedKernel\Domain\FacilityId;

final readonly class GenerateAutoScheduleDraftCommand
{
    public function __construct(
        public FacilityId $facilityId,
        public AuthenticatedActorInterface $actor,
        public int $fromWeek,
        public int $toWeek,
        public ApplyConflictMode $conflictMode = ApplyConflictMode::PreserveAbsencesAndExisting,
        public bool $includeWeekend = false,
    ) {
    }
}
