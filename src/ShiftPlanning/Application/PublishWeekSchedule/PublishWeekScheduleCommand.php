<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Application\PublishWeekSchedule;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\SharedKernel\Domain\FacilityId;

final readonly class PublishWeekScheduleCommand
{
    public function __construct(
        public FacilityId $facilityId,
        public int $year,
        public int $weekNumber,
        public AuthenticatedActorInterface $actor,
        public ?string $publishNote = null,
        public bool $forceResend = false,
    ) {
    }
}
