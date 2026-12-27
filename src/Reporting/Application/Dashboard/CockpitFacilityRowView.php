<?php

declare(strict_types=1);

namespace App\Reporting\Application\Dashboard;

use App\Contracts\Identity\FacilityLeadContactSummary;

final readonly class CockpitFacilityRowView
{
    /**
     * @param list<FacilityLeadContactSummary> $facilityLeads
     */
    public function __construct(
        public string $facilityId,
        public string $facilityName,
        public string $facilityTypeLabel,
        public int $activeStaffCount,
        public int $pendingApprovalsCount,
        public int $unpublishedWeeksCount,
        public int $openKarenzSickLeavesCount,
        public array $facilityLeads,
    ) {
    }
}
