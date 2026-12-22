<?php

declare(strict_types=1);

namespace App\Contracts\AbsenceRequests;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\SharedKernel\Domain\FacilityId;

interface TimeCorrectionOverviewProviderInterface
{
    public function loadForActor(FacilityId $facilityId, AuthenticatedActorInterface $actor): TimeCorrectionOverviewView;
}
