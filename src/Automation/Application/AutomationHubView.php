<?php

declare(strict_types=1);

namespace App\Automation\Application;

use App\Automation\Domain\Rules\ResolvedEmployeeRules;
use App\Contracts\Automation\WeekCoverageReport;
use App\Contracts\Facility\FacilityAreaSummary;
use App\Contracts\Facility\FacilitySummary;
use App\Contracts\Workspace\AutomationConfigRecord;
use App\Contracts\Workspace\RuleTemplateRecord;
use App\Contracts\Workspace\StaffMemberRecord;

final readonly class AutomationHubView
{
    /**
     * @param list<FacilityAreaSummary>                                $areas
     * @param array<string, string>                                    $areaNamesById
     * @param list<StaffMemberRecord>                                  $activeStaff
     * @param list<StaffMemberRecord>                                  $editableStaff
     * @param array<string, string>                                    $staffNamesById
     * @param array<string, list<array{week: int, staffName: string}>> $rotationPreviews
     * @param list<RuleTemplateRecord>                                 $ruleTemplates
     * @param array<string, ResolvedEmployeeRules>                     $resolvedEmployeeRulesByStaffId
     * @param array<string, true>                                      $editableStaffIds
     * @param array<string, string>                                    $shiftTypeNamesById
     */
    public function __construct(
        public FacilitySummary $facility,
        public bool $workspaceLoaded,
        public bool $isDirty,
        public int $weeksInYear,
        public int $previewWeek,
        public AutomationConfigRecord $config,
        public array $areas,
        public array $areaNamesById,
        public array $activeStaff,
        public array $editableStaff,
        public array $staffNamesById,
        public ?WeekCoverageReport $coverageReport,
        public array $rotationPreviews,
        public bool $canManageFacilityRules,
        public bool $canApplyAutomation,
        public bool $isAreaScopedPlaner,
        public array $ruleTemplates = [],
        public array $resolvedEmployeeRulesByStaffId = [],
        public array $editableStaffIds = [],
        public array $shiftTypeNamesById = [],
        public ?string $focusedStaffId = null,
    ) {
    }
}
