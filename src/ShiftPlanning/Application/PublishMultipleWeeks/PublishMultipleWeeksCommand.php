<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Application\PublishMultipleWeeks;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\SharedKernel\Domain\FacilityId;

final readonly class PublishMultipleWeeksCommand
{
    /**
     * @param list<string> $weekKeys ISO week keys in format "YYYY-Www" (e.g. "2027-W02")
     */
    public function __construct(
        public FacilityId $facilityId,
        public array $weekKeys,
        public AuthenticatedActorInterface $actor,
        public ?string $publishNote = null,
    ) {
    }
}
