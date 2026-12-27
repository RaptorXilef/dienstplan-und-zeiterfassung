<?php

declare(strict_types=1);

namespace App\Reporting\Application\Dashboard;

use App\Contracts\Security\AuthenticatedActorInterface;

final readonly class BuildRegionalDashboardQuery
{
    public function __construct(
        public AuthenticatedActorInterface $actor,
    ) {
    }
}
