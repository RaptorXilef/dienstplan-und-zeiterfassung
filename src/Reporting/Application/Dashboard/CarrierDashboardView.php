<?php

declare(strict_types=1);

namespace App\Reporting\Application\Dashboard;

final readonly class CarrierDashboardView
{
    /**
     * @param list<CarrierRegionalLeadRowView> $regionalLeads
     * @param list<CockpitFacilityRowView>     $facilities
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
        public array $regionalLeads,
        public array $facilities,
    ) {
    }
}
