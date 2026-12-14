<?php

declare(strict_types=1);

namespace App\Reporting\Application\Dashboard;

final readonly class DashboardQuickStartView
{
    /**
     * @param list<DashboardQuickStartStepView> $steps
     */
    public function __construct(
        public int $completedCount,
        public int $totalCount,
        public array $steps,
    ) {
    }
}
