<?php

declare(strict_types=1);

namespace App\Reporting\Application\Dashboard;

final readonly class DashboardOwnRequestItemView
{
    /**
     * @param array<string, string|int> $routeParams
     */
    public function __construct(
        public string $typeLabel,
        public string $dateLabel,
        public string $statusLabel,
        public string $statusBadgeClass,
        public string $routeName,
        public array $routeParams,
    ) {
    }
}
