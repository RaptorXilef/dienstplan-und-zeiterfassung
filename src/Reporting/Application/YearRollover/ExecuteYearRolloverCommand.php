<?php

declare(strict_types=1);

namespace App\Reporting\Application\YearRollover;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\SharedKernel\Domain\FacilityId;

final readonly class ExecuteYearRolloverCommand
{
    public function __construct(
        public FacilityId $facilityId,
        public int $sourceYear,
        public YearRolloverOptions $options,
        public AuthenticatedActorInterface $actor,
    ) {
    }
}
