<?php

declare(strict_types=1);

namespace App\Reporting\Application\Dashboard;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\SharedKernel\Domain\CarrierId;

final readonly class BuildCarrierDashboardQuery
{
    public function __construct(
        public CarrierId $carrierId,
        public AuthenticatedActorInterface $actor,
    ) {
    }
}
