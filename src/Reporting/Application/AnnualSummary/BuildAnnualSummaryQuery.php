<?php

declare(strict_types=1);

namespace App\Reporting\Application\AnnualSummary;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\SharedKernel\Domain\FacilityId;

final readonly class BuildAnnualSummaryQuery
{
    public function __construct(
        public FacilityId $facilityId,
        public int $year,
        public AuthenticatedActorInterface $actor,
    ) {
    }
}
