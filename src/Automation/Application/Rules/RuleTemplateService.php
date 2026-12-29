<?php

declare(strict_types=1);

namespace App\Automation\Application\Rules;

use App\Automation\Application\AutomationAccessDeniedException;
use App\Automation\Application\AutomationAccessPolicy;
use App\Automation\Domain\Rules\EffectiveEmployeeRulesResolver;
use App\Automation\Domain\Rules\ResolvedEmployeeRules;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilityRuleTemplatesUpdaterInterface;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Workspace\AutomationConfigRecord;
use App\Contracts\Workspace\EmployeeSchedulingProfileRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\RollingRulePeriod;
use App\Contracts\Workspace\RulePriority;
use App\Contracts\Workspace\RuleTemplateRecord;
use App\Contracts\Workspace\ScopedWorkspaceWriterInterface;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WorkspaceNotLoadedException;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\IdGeneratorInterface;
use App\SharedKernel\Domain\StaffId;

final readonly class RuleTemplateService
{
    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private FacilityRuleTemplatesUpdaterInterface $facilityTemplatesUpdater,
        private PlanningWorkspaceRepositoryInterface $workspaceRepository,
        private IdGeneratorInterface $idGenerator,
        private EffectiveEmployeeRulesResolver $rulesResolver = new EffectiveEmployeeRulesResolver(),
        private AutomationAccessPolicy $accessPolicy = new AutomationAccessPolicy(),
        private ?ScopedWorkspaceWriterInterface $scopedWorkspaceWriter = null,
    ) {
    }

    /**
     * @param list<int>    $blockedWeekdays
     * @param list<string> $excludedShiftTypeIds
     * @param list<string> $preferredShiftTypeIds
     * @param list<int>    $preferredWeekdays
     *
     * @return array{template: RuleTemplateRecord, templates: list<RuleTemplateRecord>}
     */
    public function saveTemplate(
        FacilityId $facilityId,
        ?string $id,
        string $name,
        RulePriority $priority,
        ?string $description,
        array $blockedWeekdays,
        array $excludedShiftTypeIds,
        array $preferredShiftTypeIds,
        array $preferredWeekdays,
        ?string $earliestStartTime,
        ?string $latestEndTime,
        ?string $maxShiftTypeId,
        ?int $maxShiftCount,
        ?RollingRulePeriod $maxShiftPeriod,
        ?bool $allowSecondaryAreas,
        ?int $sortOrder = null,
    ): array {
        $facility = $this->facilityDirectory->findSummaryById($facilityId);
        if ($facility === null) {
            throw new \InvalidArgumentException(sprintf('Einrichtung "%s" wurde nicht gefunden.', $facilityId->toString()));
        }

        $snapshot = $this->workspaceRepository->load($facility->id, $facility->planningYear);
        if ($snapshot !== null) {
            $config = $snapshot->automationConfig ?? AutomationConfigRecord::withDefaultShiftTypes($this->idGenerator);
            $knownShiftTypeIds = [];
            foreach ($config->shiftTypes as $shiftType) {
                $knownShiftTypeIds[$shiftType->id] = true;
            }
            foreach (array_merge($excludedShiftTypeIds, $preferredShiftTypeIds) as $stId) {
                if (!isset($knownShiftTypeIds[$stId])) {
                    throw new \InvalidArgumentException(sprintf('Schichttyp "%s" wurde nicht gefunden.', $stId));
                }
            }
            if ($maxShiftTypeId !== null && trim($maxShiftTypeId) !== '' && !isset($knownShiftTypeIds[trim($maxShiftTypeId)])) {
                throw new \InvalidArgumentException(sprintf('Schichttyp "%s" fuer das rollierende Limit wurde nicht gefunden.', $maxShiftTypeId));
            }
        }

        $existing = $facility->ruleTemplates;
        $trimmedId = $id !== null ? trim($id) : '';
        $matchedIndex = null;
        $maxSortOrder = -1;
        foreach ($existing as $idx => $item) {
            if ($item->sortOrder > $maxSortOrder) {
                $maxSortOrder = $item->sortOrder;
            }
            if ($trimmedId !== '' && $item->id === $trimmedId) {
                $matchedIndex = $idx;
            }
        }

        $recordId = $trimmedId !== '' ? $trimmedId : $this->idGenerator->generateUuidV7();
        $resolvedSortOrder = $sortOrder ?? ($matchedIndex !== null ? $existing[$matchedIndex]->sortOrder : $maxSortOrder + 1);

        $record = new RuleTemplateRecord(
            id: $recordId,
            name: $name,
            priority: $priority,
            description: $description,
            blockedWeekdays: $blockedWeekdays,
            excludedShiftTypeIds: $excludedShiftTypeIds,
            preferredShiftTypeIds: $preferredShiftTypeIds,
            preferredWeekdays: $preferredWeekdays,
            earliestStartTime: $earliestStartTime,
            latestEndTime: $latestEndTime,
            maxShiftTypeId: $maxShiftTypeId,
            maxShiftCount: $maxShiftCount,
            maxShiftPeriod: $maxShiftPeriod,
            allowSecondaryAreas: $allowSecondaryAreas,
            sortOrder: $resolvedSortOrder,
        );

        $nextList = $existing;
        if ($matchedIndex !== null) {
            $nextList[$matchedIndex] = $record;
        } else {
            $nextList[] = $record;
        }

        $normalized = RuleTemplateRecord::normalizeList(array_values($nextList));
        $this->facilityTemplatesUpdater->replaceTemplates($facility->id, $normalized);

        return [
            'template' => $record,
            'templates' => $normalized,
        ];
    }

    /**
     * Deletes a facility rule template and prunes stale references in the current planning year.
     *
     * @return list<RuleTemplateRecord>
     */
    public function deleteTemplate(FacilityId $facilityId, string $templateId): array
    {
        $facility = $this->facilityDirectory->findSummaryById($facilityId);
        if ($facility === null) {
            throw new \InvalidArgumentException(sprintf('Einrichtung "%s" wurde nicht gefunden.', $facilityId->toString()));
        }

        $trimmedId = trim($templateId);
        $remaining = [];
        $found = false;
        foreach ($facility->ruleTemplates as $existing) {
            if ($existing->id === $trimmedId) {
                $found = true;
                continue;
            }
            $remaining[] = $existing;
        }

        if (!$found) {
            throw new RuleTemplateNotFoundException(sprintf('Regelvorlage "%s" wurde nicht gefunden.', $templateId));
        }

        $normalized = RuleTemplateRecord::normalizeList($remaining);
        $this->facilityTemplatesUpdater->replaceTemplates($facility->id, $normalized);

        $snapshot = $this->workspaceRepository->load($facility->id, $facility->planningYear);
        if ($snapshot !== null && $snapshot->automationConfig !== null) {
            $config = $snapshot->automationConfig;
            $prunedProfiles = [];
            $profilesChanged = false;
            foreach ($config->employeeProfiles as $profile) {
                if (in_array($trimmedId, $profile->assignedRuleTemplateIds, true)) {
                    $filtered = array_values(array_filter(
                        $profile->assignedRuleTemplateIds,
                        static fn (string $assignedId): bool => $assignedId !== $trimmedId,
                    ));
                    $prunedProfiles[] = $profile->withAssignedRuleTemplateIds($filtered);
                    $profilesChanged = true;
                } else {
                    $prunedProfiles[] = $profile;
                }
            }
            if ($profilesChanged) {
                $updatedConfig = $config->withEmployeeProfiles($prunedProfiles);
                $scopedWriter = $this->scopedWorkspaceWriter
                    ?? ($this->workspaceRepository instanceof ScopedWorkspaceWriterInterface ? $this->workspaceRepository : null);
                if ($scopedWriter !== null) {
                    $scopedWriter->saveAutomationConfig($facility->id, $facility->planningYear, $updatedConfig);
                } else {
                    $this->workspaceRepository->save($snapshot->withAutomationConfig($updatedConfig));
                }
            }
        }

        return $normalized;
    }

    /**
     * Non-destructively assigns a facility rule template to an employee without mutating custom rules.
     */
    public function assignTemplateToStaff(
        FacilityId $facilityId,
        AuthenticatedActorInterface $actor,
        StaffId $staffId,
        string $templateId,
    ): ResolvedEmployeeRules {
        return $this->mutateStaffTemplateAssignment($facilityId, $actor, $staffId, $templateId, assign: true);
    }

    /**
     * Non-destructively removes a single rule template from an employee, leaving all other templates
     * and all custom personal rules 100% intact.
     */
    public function unassignTemplateFromStaff(
        FacilityId $facilityId,
        AuthenticatedActorInterface $actor,
        StaffId $staffId,
        string $templateId,
    ): ResolvedEmployeeRules {
        return $this->mutateStaffTemplateAssignment($facilityId, $actor, $staffId, $templateId, assign: false);
    }

    private function mutateStaffTemplateAssignment(
        FacilityId $facilityId,
        AuthenticatedActorInterface $actor,
        StaffId $staffId,
        string $templateId,
        bool $assign,
    ): ResolvedEmployeeRules {
        $facility = $this->facilityDirectory->findSummaryById($facilityId);
        if ($facility === null) {
            throw new \InvalidArgumentException(sprintf('Einrichtung "%s" wurde nicht gefunden.', $facilityId->toString()));
        }

        $trimmedTemplateId = trim($templateId);
        $templatesById = [];
        foreach ($facility->ruleTemplates as $tpl) {
            $templatesById[$tpl->id] = $tpl;
        }
        if ($assign && !isset($templatesById[$trimmedTemplateId])) {
            throw new RuleTemplateNotFoundException(sprintf('Regelvorlage "%s" wurde nicht gefunden.', $templateId));
        }

        $snapshot = $this->workspaceRepository->load($facility->id, $facility->planningYear);
        if ($snapshot === null) {
            throw WorkspaceNotLoadedException::forFacilityYear($facility->id, $facility->planningYear);
        }

        $staff = $this->findStaffMember($snapshot->staffMembers, $staffId);
        if ($staff === null) {
            throw new \InvalidArgumentException('Ausgewaehlte mitarbeitende Person wurde nicht gefunden.');
        }

        if (!$this->accessPolicy->isStaffEditableByActor($actor, $staff)) {
            throw new AutomationAccessDeniedException('Mitarbeitende Person liegt ausserhalb Ihrer freigegebenen Bereiche.');
        }

        $config = $snapshot->automationConfig ?? AutomationConfigRecord::withDefaultShiftTypes($this->idGenerator);
        $defaultProfile = EmployeeSchedulingProfileRecord::defaultFor($staff);
        $existingProfile = $config->findEmployeeProfile($staff->id) ?? $defaultProfile;

        $nextIds = $existingProfile->assignedRuleTemplateIds;
        if ($assign) {
            if (!in_array($trimmedTemplateId, $nextIds, true)) {
                $nextIds[] = $trimmedTemplateId;
            }
        } else {
            $nextIds = array_values(array_filter(
                $nextIds,
                static fn (string $id): bool => $id !== $trimmedTemplateId,
            ));
        }

        $updatedProfile = $existingProfile->withAssignedRuleTemplateIds($nextIds);

        $updatedProfiles = [];
        $replaced = false;
        foreach ($config->employeeProfiles as $existing) {
            if ($existing->staffId->equals($staff->id)) {
                $updatedProfiles[] = $updatedProfile;
                $replaced = true;
            } else {
                $updatedProfiles[] = $existing;
            }
        }
        if (!$replaced) {
            $updatedProfiles[] = $updatedProfile;
        }

        $updatedConfig = $config->withEmployeeProfiles($updatedProfiles);
        $scopedWriter = $this->scopedWorkspaceWriter
            ?? ($this->workspaceRepository instanceof ScopedWorkspaceWriterInterface ? $this->workspaceRepository : null);
        if ($scopedWriter !== null) {
            $scopedWriter->saveAutomationConfig($facility->id, $facility->planningYear, $updatedConfig);
        } else {
            $this->workspaceRepository->save($snapshot->withAutomationConfig($updatedConfig));
        }

        $shiftTypesById = [];
        foreach ($config->shiftTypes as $shiftType) {
            $shiftTypesById[$shiftType->id] = $shiftType;
        }

        return $this->rulesResolver->resolve(
            directProfile: $updatedProfile,
            templatesById: $templatesById,
            shiftTypesById: $shiftTypesById,
            defaultProfile: $defaultProfile,
        );
    }

    /**
     * @param list<StaffMemberRecord> $staffMembers
     */
    private function findStaffMember(array $staffMembers, StaffId $staffId): ?StaffMemberRecord
    {
        foreach ($staffMembers as $member) {
            if ($member->id->equals($staffId)) {
                return $member;
            }
        }

        return null;
    }
}
