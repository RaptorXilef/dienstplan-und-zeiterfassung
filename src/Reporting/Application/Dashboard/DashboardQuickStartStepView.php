<?php

declare(strict_types=1);

namespace App\Reporting\Application\Dashboard;

final readonly class DashboardQuickStartStepView
{
    /**
     * @param array<string, string|int> $routeParams
     */
    public function __construct(
        public string $key,
        public string $title,
        public string $description,
        public bool $completed,
        public ?string $routeName,
        public array $routeParams,
        public ?string $ctaLabel,
    ) {
    }
}
