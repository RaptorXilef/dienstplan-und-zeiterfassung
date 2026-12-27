<?php

declare(strict_types=1);

namespace App\Reporting\Application\Dashboard;

final readonly class CockpitAggregatedKpisView
{
    public function __construct(
        public int $facilitiesCount,
        public int $activeStaffTotal,
        public int $pendingAbsenceAndRemoteTotal,
        public int $pendingTimeCorrectionsTotal,
        public int $openShiftChangesTotal,
        public int $unpublishedWeeksTotal,
        public int $openKarenzSickLeavesTotal,
    ) {
    }
}
