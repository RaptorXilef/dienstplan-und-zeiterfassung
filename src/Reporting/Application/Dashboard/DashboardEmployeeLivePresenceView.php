<?php

declare(strict_types=1);

namespace App\Reporting\Application\Dashboard;

/**
 * Strictly DSGVO-safe employee live-presence projection (currently present staff ONLY).
 *
 * Intentionally omits absent, sick, planned-not-clocked-in, and checked-out staff.
 */
final readonly class DashboardEmployeeLivePresenceView
{
    /**
     * @param list<DashboardLivePresencePersonView> $workingStaff
     * @param list<DashboardLivePresencePersonView> $onBreakStaff
     */
    public function __construct(
        public array $workingStaff,
        public array $onBreakStaff,
    ) {
    }

    public function presentCount(): int
    {
        return count($this->workingStaff) + count($this->onBreakStaff);
    }
}
