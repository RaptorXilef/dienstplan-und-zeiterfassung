<?php

declare(strict_types=1);

namespace App\StaffManagement\Application\ListStaffMembers;

final readonly class StaffListResult
{
    /**
     * @param list<StaffMemberDetailView>           $detailMembers
     * @param list<StaffMemberPlanningView>         $planningMembers
     * @param list<array{id: string, name: string}> $areas
     */
    public function __construct(
        public bool $workspaceLoaded,
        public bool $isDirty,
        public bool $includesSensitiveBalances,
        public array $detailMembers = [],
        public array $planningMembers = [],
        public array $areas = [],
    ) {
    }
}
