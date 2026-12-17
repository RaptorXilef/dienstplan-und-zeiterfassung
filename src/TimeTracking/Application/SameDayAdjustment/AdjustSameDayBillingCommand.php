<?php

declare(strict_types=1);

namespace App\TimeTracking\Application\SameDayAdjustment;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\SharedKernel\Domain\FacilityId;

final readonly class AdjustSameDayBillingCommand
{
    public function __construct(
        public FacilityId $facilityId,
        public AuthenticatedActorInterface $actor,
        public ?string $newBillingStartTime,
        public ?string $newBillingEndTime,
        public ?string $reasonPreset,
        public ?string $reasonNote,
        public bool $truthfulnessConfirmed,
    ) {
    }
}
