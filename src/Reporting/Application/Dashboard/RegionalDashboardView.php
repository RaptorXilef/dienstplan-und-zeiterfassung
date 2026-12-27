<?php

declare(strict_types=1);

namespace App\Reporting\Application\Dashboard;

final readonly class RegionalDashboardView
{
    /**
     * @param list<CockpitFacilityRowView> $facilities
     */
    public function __construct(
        public string $carrierId,
        public string $carrierName,
        public string $todayLabel,
        public int $currentIsoYear,
        public int $currentIsoWeek,
        public int $nextIsoYear,
        public int $nextIsoWeek,
        public string $actorDisplayName,
        public CockpitAggregatedKpisView $kpis,
        public array $facilities,
    ) {
    }
}
