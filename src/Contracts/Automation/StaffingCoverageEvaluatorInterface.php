<?php

declare(strict_types=1);

namespace App\Contracts\Automation;

use App\Contracts\Workspace\StaffingRuleRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WeekScheduleRecord;

interface StaffingCoverageEvaluatorInterface
{
    /**
     * @param list<StaffMemberRecord>  $staffMembers
     * @param list<StaffingRuleRecord> $rules
     * @param array<string, string>    $areaNamesById
     */
    public function evaluate(
        WeekScheduleRecord $weekSchedule,
        array $staffMembers,
        array $rules,
        array $areaNamesById = [],
        ?int $planningYear = null,
    ): WeekCoverageReport;
}
