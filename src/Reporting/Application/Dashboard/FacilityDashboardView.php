<?php

declare(strict_types=1);

namespace App\Reporting\Application\Dashboard;

final readonly class FacilityDashboardView
{
    public function __construct(
        public string $facilityId,
        public string $facilityName,
        public string $facilityTypeLabel,
        public int $planningYear,
        public bool $workspaceLoaded,
        public bool $isDirty,
        public bool $timeTrackingEnabled,
        public string $todayIso,
        public string $todayLabel,
        public int $currentIsoYear,
        public int $currentIsoWeek,
        public bool $isWeekend,
        public string $actorDisplayName,
        public string $actorRoleLabel,
        public ?DashboardEmployeeSectionView $employeeSection,
        public ?DashboardManagementSectionView $managementSection,
    ) {
    }
}
