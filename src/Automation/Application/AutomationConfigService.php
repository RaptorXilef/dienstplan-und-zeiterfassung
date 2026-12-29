<?php

declare(strict_types=1);

namespace App\Automation\Application;

use App\Automation\Domain\ApplyConflictMode;
use App\Automation\Domain\AutomationApplySummary;
use App\Automation\Domain\DefaultStaffingRulesFactory;
use App\Automation\Domain\Rules\EffectiveEmployeeRulesResolver;
use App\Automation\Domain\ScheduleApplicationEngine;
use App\Contracts\Automation\AutoPlanningMode;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilitySummary;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Workspace\AutomationConfigRecord;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeSchedulingProfileRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\RecurringPatternRecord;
use App\Contracts\Workspace\RollingRotationRecord;
use App\Contracts\Workspace\ScopedWorkspaceWriterInterface;
use App\Contracts\Workspace\ShiftTypeRecord;
use App\Contracts\Workspace\StaffingRuleRecord;
use App\Contracts\Workspace\StaffingRuleScopeMode;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\StaffSecondmentLookupInterface;
use App\Contracts\Workspace\StaffSecondmentRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WeekTemplateRecord;
use App\Contracts\Workspace\WorkspaceNotLoadedException;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\IdGeneratorInterface;
use App\SharedKernel\Domain\IsoWeek;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\TimeOfDay;

final readonly class AutomationConfigService
{
    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private PlanningWorkspaceRepositoryInterface $workspaceRepository,
        private IdGeneratorInterface $idGenerator,
        private ScheduleApplicationEngine $applicationEngine = new ScheduleApplicationEngine(),
        private AutomationAccessPolicy $accessPolicy = new AutomationAccessPolicy(),
        private EffectiveEmployeeRulesResolver $employeeRulesResolver = new EffectiveEmployeeRulesResolver(),
        private ?StaffSecondmentLookupInterface $secondmentLookup = null,
        private ?ScopedWorkspaceWriterInterface $scopedWorkspaceWriter = null,
    ) {
    }

    public function loadHubData(
        FacilityId $facilityId,
        AuthenticatedActorInterface $actor,
        ?int $requestedPreviewWeek = null,
        ?string $requestedFocusedStaffId = null,
    ): AutomationHubView {
        $facility = $this->requireFacility($facilityId);
        $areas = $this->facilityDirectory->findAreasByFacilityId($facility->id);
        $areaNamesById = [];
        foreach ($areas as $area) {
            $areaNamesById[$area->id->toString()] = $area->name;
        }

        $weeksInYear = IsoWeek::weeksInYear($facility->planningYear);
        $todayWeek = IsoWeek::fromDate(new \DateTimeImmutable('today'));
        $defaultWeek = $todayWeek->year === $facility->planningYear ? $todayWeek->week : 1;
        $previewWeek = $requestedPreviewWeek !== null
            ? max(1, min($weeksInYear, $requestedPreviewWeek))
            : $defaultWeek;

        $snapshot = $this->workspaceRepository->load($facility->id, $facility->planningYear);
        $canManageFacilityRules = $this->accessPolicy->canManageFacilityRules($actor);
        $canApplyAutomation = $this->accessPolicy->canApplyAutomation($actor);
        $allowedAreaIds = $this->accessPolicy->allowedAreaIdsForActor($actor);

        if ($snapshot === null) {
            return new AutomationHubView(
                facility: $facility,
                workspaceLoaded: false,
                isDirty: false,
                weeksInYear: $weeksInYear,
                previewWeek: $previewWeek,
                config: AutomationConfigRecord::withDefaultShiftTypes(),
                areas: $areas,
                areaNamesById: $areaNamesById,
                activeStaff: [],
                editableStaff: [],
                staffNamesById: [],
                rotationPreviews: [],
                canManageFacilityRules: $canManageFacilityRules,
                canApplyAutomation: $canApplyAutomation,
                isAreaScopedPlaner: $allowedAreaIds !== [],
                ruleTemplates: $facility->ruleTemplates,
            );
        }

        foreach ($snapshot->areas as $area) {
            $areaNamesById[$area->id->toString()] ??= $area->name;
        }

        $config = $snapshot->automationConfig ?? AutomationConfigRecord::withDefaultShiftTypes();
        $activeStaff = array_values(array_filter(
            $snapshot->staffMembers,
            static fn (StaffMemberRecord $member): bool => $member->isActive && $member->isScheduledInRoster,
        ));
        $editableStaff = array_values(array_filter(
            $activeStaff,
            fn (StaffMemberRecord $member): bool => $this->accessPolicy->isStaffEditableByActor($actor, $member),
        ));

        $staffNamesById = [];
        foreach ($snapshot->staffMembers as $member) {
            $staffNamesById[$member->id->toString()] = $member->displayName;
        }

        $rotationPreviews = [];
        $previewEndWeek = min($weeksInYear, $previewWeek + 5);
        foreach ($config->rollingRotations as $rotation) {
            $previewRows = [];
            foreach ($this->applicationEngine->previewRollingRotation($rotation, $previewWeek, $previewEndWeek, $facility->planningYear) as $weekNum => $assignedStaffId) {
                $previewRows[] = [
                    'week' => $weekNum,
                    'staffName' => $staffNamesById[$assignedStaffId->toString()] ?? 'Unbekannt',
                ];
            }
            $rotationPreviews[$rotation->id] = $previewRows;
        }

        $editableStaffIds = [];
        foreach ($editableStaff as $editableMember) {
            $editableStaffIds[$editableMember->id->toString()] = true;
        }

        $shiftTypesById = [];
        $shiftTypeNamesById = [];
        foreach ($config->shiftTypes as $shiftType) {
            $shiftTypesById[$shiftType->id] = $shiftType;
            $shiftTypeNamesById[$shiftType->id] = $shiftType->name;
        }

        $templatesById = [];
        foreach ($facility->ruleTemplates as $ruleTemplate) {
            $templatesById[$ruleTemplate->id] = $ruleTemplate;
        }

        $resolvedEmployeeRulesByStaffId = [];
        $focusedStaffId = null;
        $trimmedFocusedStaff = $requestedFocusedStaffId !== null ? trim($requestedFocusedStaffId) : '';
        foreach ($activeStaff as $member) {
            $memberId = $member->id->toString();
            if ($trimmedFocusedStaff !== '' && $memberId === $trimmedFocusedStaff) {
                $focusedStaffId = $memberId;
            }
            $defaultProfile = EmployeeSchedulingProfileRecord::defaultFor($member);
            $directProfile = $config->findEmployeeProfile($member->id) ?? $defaultProfile;
            $resolvedEmployeeRulesByStaffId[$memberId] = $this->employeeRulesResolver->resolve(
                directProfile: $directProfile,
                templatesById: $templatesById,
                shiftTypesById: $shiftTypesById,
                defaultProfile: $defaultProfile,
            );
        }

        return new AutomationHubView(
            facility: $facility,
            workspaceLoaded: true,
            isDirty: $this->workspaceRepository->isDirty($facility->id, $facility->planningYear),
            weeksInYear: $weeksInYear,
            previewWeek: $previewWeek,
            config: $config,
            areas: $areas,
            areaNamesById: $areaNamesById,
            activeStaff: $activeStaff,
            editableStaff: $editableStaff,
            staffNamesById: $staffNamesById,
            rotationPreviews: $rotationPreviews,
            canManageFacilityRules: $canManageFacilityRules,
            canApplyAutomation: $canApplyAutomation,
            isAreaScopedPlaner: $allowedAreaIds !== [],
            ruleTemplates: $facility->ruleTemplates,
            resolvedEmployeeRulesByStaffId: $resolvedEmployeeRulesByStaffId,
            editableStaffIds: $editableStaffIds,
            shiftTypeNamesById: $shiftTypeNamesById,
            focusedStaffId: $focusedStaffId,
        );
    }

    public function saveShiftType(
        FacilityId $facilityId,
        ?string $id,
        string $code,
        string $name,
        string $startTime,
        string $endTime,
        int $sortOrder = 0,
    ): ShiftTypeRecord {
        [$facility, $snapshot, $config] = $this->loadMutableContext($facilityId);

        $start = TimeOfDay::fromString($startTime);
        $end = TimeOfDay::fromString($endTime);
        $trimmedId = $id !== null ? trim($id) : '';
        $recordId = $trimmedId !== '' ? $trimmedId : $this->idGenerator->generateUuidV7();

        $record = new ShiftTypeRecord(
            id: $recordId,
            code: $code,
            name: $name,
            startHour: $start->hour,
            startMinute: $start->minute,
            endHour: $end->hour,
            endMinute: $end->minute,
            sortOrder: $sortOrder,
        );

        $updated = [];
        $replaced = false;
        foreach ($config->shiftTypes as $existing) {
            if ($existing->id === $record->id) {
                $updated[] = $record;
                $replaced = true;
            } else {
                $updated[] = $existing;
            }
        }
        if (!$replaced) {
            $updated[] = $record;
        }

        $this->persistAutomationConfig($snapshot, $config->withShiftTypes($updated));

        return $record;
    }

    public function deleteShiftType(FacilityId $facilityId, string $shiftTypeId): void
    {
        [, $snapshot, $config] = $this->loadMutableContext($facilityId);

        $remaining = array_values(array_filter(
            $config->shiftTypes,
            static fn (ShiftTypeRecord $item): bool => $item->id !== $shiftTypeId,
        ));

        $this->persistAutomationConfig($snapshot, $config->withShiftTypes($remaining));
    }

    public function restoreDefaultShiftTypes(FacilityId $facilityId): void
    {
        [, $snapshot, $config] = $this->loadMutableContext($facilityId);

        $defaults = AutomationConfigRecord::defaultShiftTypes($this->idGenerator);
        $this->persistAutomationConfig($snapshot, $config->withShiftTypes($defaults));
    }

    /**
     * @param list<int> $weekdays
     */
    public function saveStaffingRule(
        FacilityId $facilityId,
        ?string $id,
        string $name,
        ?AreaId $areaId,
        array $weekdays,
        ?string $shiftTypeId,
        ?string $startTime,
        ?string $endTime,
        int $minStaff,
        ?int $idealStaff,
        ?int $maxStaff,
        int $minQualifiedAdults,
        bool $requireKeyHolder,
        bool $isActive = true,
        ?StaffingRuleScopeMode $scopeMode = null,
    ): StaffingRuleRecord {
        [$facility, $snapshot, $config] = $this->loadMutableContext($facilityId);

        $resolvedScope = $scopeMode ?? ($areaId !== null ? StaffingRuleScopeMode::Area : StaffingRuleScopeMode::Facility);
        $effectiveAreaId = $resolvedScope === StaffingRuleScopeMode::Area ? $areaId : null;

        if ($effectiveAreaId !== null) {
            $this->assertAreaBelongsToFacility($facility->id, $effectiveAreaId);
        }

        $resolvedShiftTypeId = ($shiftTypeId !== null && trim($shiftTypeId) !== '') ? trim($shiftTypeId) : null;
        if ($resolvedShiftTypeId !== null) {
            $shiftType = $config->findShiftTypeById($resolvedShiftTypeId);
            if ($shiftType === null) {
                throw new \InvalidArgumentException('Ausgewaehlter Schichttyp wurde nicht gefunden.');
            }
            $start = ($startTime !== null && trim($startTime) !== '')
                ? TimeOfDay::fromString($startTime)
                : new TimeOfDay($shiftType->startHour, $shiftType->startMinute);
            $end = ($endTime !== null && trim($endTime) !== '')
                ? TimeOfDay::fromString($endTime)
                : new TimeOfDay($shiftType->endHour, $shiftType->endMinute);
        } else {
            if ($startTime === null || trim($startTime) === '' || $endTime === null || trim($endTime) === '') {
                throw new \InvalidArgumentException('Bitte Start- und Endzeit oder einen Schichttyp angeben.');
            }
            $start = TimeOfDay::fromString($startTime);
            $end = TimeOfDay::fromString($endTime);
        }

        $trimmedId = $id !== null ? trim($id) : '';
        $recordId = $trimmedId !== '' ? $trimmedId : $this->idGenerator->generateUuidV7();

        $record = new StaffingRuleRecord(
            id: $recordId,
            name: $name,
            areaId: $effectiveAreaId,
            weekdays: $weekdays,
            shiftTypeId: $resolvedShiftTypeId,
            startHour: $start->hour,
            startMinute: $start->minute,
            endHour: $end->hour,
            endMinute: $end->minute,
            minStaff: $minStaff,
            idealStaff: $idealStaff,
            maxStaff: $maxStaff,
            minQualifiedAdults: $minQualifiedAdults,
            requireKeyHolder: $requireKeyHolder,
            isActive: $isActive,
            scopeMode: $resolvedScope,
        );

        $updated = [];
        $replaced = false;
        foreach ($config->staffingRules as $existing) {
            if ($existing->id === $record->id) {
                $updated[] = $record;
                $replaced = true;
            } else {
                $updated[] = $existing;
            }
        }
        if (!$replaced) {
            $updated[] = $record;
        }

        $this->persistAutomationConfig($snapshot, $config->withStaffingRules($updated));

        return $record;
    }

    /**
     * @param list<int> $weekdays
     */
    public function updateStaffingRule(
        FacilityId $facilityId,
        string $ruleId,
        string $name,
        ?AreaId $areaId,
        array $weekdays,
        ?string $shiftTypeId,
        ?string $startTime,
        ?string $endTime,
        int $minStaff,
        ?int $idealStaff,
        ?int $maxStaff,
        int $minQualifiedAdults,
        bool $requireKeyHolder,
        bool $isActive = true,
        ?StaffingRuleScopeMode $scopeMode = null,
    ): StaffingRuleRecord {
        [$facility, $snapshot, $config] = $this->loadMutableContext($facilityId);

        $trimmedRuleId = trim($ruleId);
        $existsInFacility = false;
        foreach ($config->staffingRules as $existingRule) {
            if ($existingRule->id === $trimmedRuleId) {
                $existsInFacility = true;
                break;
            }
        }
        if ($trimmedRuleId === '' || !$existsInFacility) {
            throw StaffingRuleNotFoundException::forId($ruleId);
        }

        $resolvedScope = $scopeMode ?? ($areaId !== null ? StaffingRuleScopeMode::Area : StaffingRuleScopeMode::Facility);
        $effectiveAreaId = $resolvedScope === StaffingRuleScopeMode::Area ? $areaId : null;

        if ($effectiveAreaId !== null) {
            $this->assertAreaBelongsToFacility($facility->id, $effectiveAreaId);
        }

        $resolvedShiftTypeId = ($shiftTypeId !== null && trim($shiftTypeId) !== '') ? trim($shiftTypeId) : null;
        if ($resolvedShiftTypeId !== null) {
            $shiftType = $config->findShiftTypeById($resolvedShiftTypeId);
            if ($shiftType === null) {
                throw new \InvalidArgumentException('Ausgewaehlter Schichttyp wurde nicht gefunden.');
            }
            $start = ($startTime !== null && trim($startTime) !== '')
                ? TimeOfDay::fromString($startTime)
                : new TimeOfDay($shiftType->startHour, $shiftType->startMinute);
            $end = ($endTime !== null && trim($endTime) !== '')
                ? TimeOfDay::fromString($endTime)
                : new TimeOfDay($shiftType->endHour, $shiftType->endMinute);
        } else {
            if ($startTime === null || trim($startTime) === '' || $endTime === null || trim($endTime) === '') {
                throw new \InvalidArgumentException('Bitte Start- und Endzeit oder einen Schichttyp angeben.');
            }
            $start = TimeOfDay::fromString($startTime);
            $end = TimeOfDay::fromString($endTime);
        }

        $record = new StaffingRuleRecord(
            id: $trimmedRuleId,
            name: $name,
            areaId: $effectiveAreaId,
            weekdays: $weekdays,
            shiftTypeId: $resolvedShiftTypeId,
            startHour: $start->hour,
            startMinute: $start->minute,
            endHour: $end->hour,
            endMinute: $end->minute,
            minStaff: $minStaff,
            idealStaff: $idealStaff,
            maxStaff: $maxStaff,
            minQualifiedAdults: $minQualifiedAdults,
            requireKeyHolder: $requireKeyHolder,
            isActive: $isActive,
            scopeMode: $resolvedScope,
        );

        $updated = [];
        foreach ($config->staffingRules as $existing) {
            $updated[] = $existing->id === $record->id ? $record : $existing;
        }

        $this->persistAutomationConfig($snapshot, $config->withStaffingRules($updated));

        return $record;
    }

    public function toggleStaffingRule(FacilityId $facilityId, string $ruleId): StaffingRuleRecord
    {
        [, $snapshot, $config] = $this->loadMutableContext($facilityId);

        $toggled = null;
        $updated = [];
        foreach ($config->staffingRules as $rule) {
            if ($rule->id === $ruleId) {
                $toggled = new StaffingRuleRecord(
                    id: $rule->id,
                    name: $rule->name,
                    areaId: $rule->areaId,
                    weekdays: $rule->weekdays,
                    shiftTypeId: $rule->shiftTypeId,
                    startHour: $rule->startHour,
                    startMinute: $rule->startMinute,
                    endHour: $rule->endHour,
                    endMinute: $rule->endMinute,
                    minStaff: $rule->minStaff,
                    idealStaff: $rule->idealStaff,
                    maxStaff: $rule->maxStaff,
                    minQualifiedAdults: $rule->minQualifiedAdults,
                    requireKeyHolder: $rule->requireKeyHolder,
                    isActive: !$rule->isActive,
                    scopeMode: $rule->scopeMode,
                );
                $updated[] = $toggled;
            } else {
                $updated[] = $rule;
            }
        }

        if ($toggled === null) {
            throw new \InvalidArgumentException('Besetzungsregel wurde nicht gefunden.');
        }

        $this->persistAutomationConfig($snapshot, $config->withStaffingRules($updated));

        return $toggled;
    }

    public function deleteStaffingRule(FacilityId $facilityId, string $ruleId): void
    {
        [, $snapshot, $config] = $this->loadMutableContext($facilityId);

        $remaining = array_values(array_filter(
            $config->staffingRules,
            static fn (StaffingRuleRecord $rule): bool => $rule->id !== $ruleId,
        ));

        $this->persistAutomationConfig($snapshot, $config->withStaffingRules($remaining));
    }

    public function loadDefaultStaffingRulePreset(FacilityId $facilityId): void
    {
        [, $snapshot, $config] = $this->loadMutableContext($facilityId);

        $shiftTypes = $config->shiftTypes !== []
            ? $config->shiftTypes
            : AutomationConfigRecord::defaultShiftTypes($this->idGenerator);
        $presetRules = DefaultStaffingRulesFactory::createKitaHortPreset($shiftTypes, $this->idGenerator);

        $this->persistAutomationConfig(
            $snapshot,
            $config->withShiftTypes($shiftTypes)->withStaffingRules($presetRules),
        );
    }

    public function saveWeekAsTemplate(
        FacilityId $facilityId,
        AuthenticatedActorInterface $actor,
        int $sourceWeek,
        string $name,
        string $description = '',
    ): WeekTemplateRecord {
        [$facility, $snapshot, $config] = $this->loadMutableContext($facilityId);

        $weeksInYear = IsoWeek::weeksInYear($facility->planningYear);
        if ($sourceWeek < 1 || $sourceWeek > $weeksInYear) {
            throw new \InvalidArgumentException(sprintf('Quell-Kalenderwoche muss zwischen 1 und %d liegen.', $weeksInYear));
        }

        $weekSchedule = $this->findWeekSchedule($snapshot, $sourceWeek);

        $staffById = [];
        foreach ($snapshot->staffMembers as $member) {
            $staffById[$member->id->toString()] = $member;
        }

        $capturedRows = [];
        foreach ($weekSchedule->employeeRows as $row) {
            $staff = $staffById[$row->staffId->toString()] ?? null;
            if ($staff === null || !$staff->isActive || !$staff->isScheduledInRoster) {
                continue;
            }
            if (!$this->accessPolicy->isStaffEditableByActor($actor, $staff)) {
                continue;
            }
            // Weekly templates capture Monday-Friday only; weekend event shifts remain manual.
            $weekdayOnlyDays = [];
            foreach ($row->days as $dayOfWeek => $dayEntry) {
                if ($dayOfWeek >= 1 && $dayOfWeek <= 5) {
                    $weekdayOnlyDays[$dayOfWeek] = $dayEntry;
                }
            }
            if ($weekdayOnlyDays === [] && $row->weeklyWorkDaysOverride === null) {
                continue;
            }
            $capturedRows[] = new EmployeeWeekRecord(
                staffId: $row->staffId,
                days: $weekdayOnlyDays,
                weeklyWorkDaysOverride: $row->weeklyWorkDaysOverride,
                extraRowVisible: $row->extraRowVisible,
            );
        }

        $template = new WeekTemplateRecord(
            id: $this->idGenerator->generateUuidV7(),
            name: $name,
            description: $description,
            rows: $capturedRows,
        );

        $templates = $config->weekTemplates;
        $templates[] = $template;

        $this->persistAutomationConfig($snapshot, $config->withWeekTemplates($templates));

        return $template;
    }

    public function deleteWeekTemplate(FacilityId $facilityId, string $templateId): void
    {
        [, $snapshot, $config] = $this->loadMutableContext($facilityId);

        $remaining = array_values(array_filter(
            $config->weekTemplates,
            static fn (WeekTemplateRecord $template): bool => $template->id !== $templateId,
        ));

        $this->persistAutomationConfig($snapshot, $config->withWeekTemplates($remaining));
    }

    public function applyWeekTemplate(
        FacilityId $facilityId,
        AuthenticatedActorInterface $actor,
        string $templateId,
        int $fromWeek,
        int $toWeek,
        ApplyConflictMode $conflictMode,
    ): AutomationApplySummary {
        [, $snapshot, $config] = $this->loadMutableContext($facilityId);

        $template = $config->findWeekTemplateById($templateId);
        if ($template === null) {
            throw new \InvalidArgumentException('Wochenvorlage wurde nicht gefunden.');
        }

        $result = $this->applicationEngine->applyWeekTemplate(
            snapshot: $snapshot,
            template: $template,
            fromWeek: $fromWeek,
            toWeek: $toWeek,
            conflictMode: $conflictMode,
            allowedAreaIds: $this->accessPolicy->allowedAreaIdsForActor($actor),
            outgoingSecondmentsByStaff: $this->loadOutgoingSecondmentsByStaff($facilityId, $snapshot->planningYear, $fromWeek, $toWeek),
        );

        $this->persistChangedWeeks($snapshot, $result->snapshot);

        return $result->summary;
    }

    /**
     * @param array<int, DayEntryRecord> $days
     */
    public function saveRecurringPattern(
        FacilityId $facilityId,
        AuthenticatedActorInterface $actor,
        ?string $id,
        string $name,
        StaffId $staffId,
        array $days,
        bool $isActive = true,
    ): RecurringPatternRecord {
        [, $snapshot, $config] = $this->loadMutableContext($facilityId);

        $staff = $this->requireEditableStaff($snapshot, $actor, $staffId);
        if ($days === []) {
            throw new \InvalidArgumentException('Mindestens ein Wochentag muss im Muster hinterlegt sein.');
        }

        $trimmedId = $id !== null ? trim($id) : '';
        $recordId = $trimmedId !== '' ? $trimmedId : $this->idGenerator->generateUuidV7();

        $pattern = new RecurringPatternRecord(
            id: $recordId,
            name: $name,
            staffId: $staff->id,
            days: $days,
            isActive: $isActive,
        );

        $updated = [];
        $replaced = false;
        foreach ($config->recurringPatterns as $existing) {
            if ($existing->id === $pattern->id) {
                $updated[] = $pattern;
                $replaced = true;
            } else {
                $updated[] = $existing;
            }
        }
        if (!$replaced) {
            $updated[] = $pattern;
        }

        $this->persistAutomationConfig($snapshot, $config->withRecurringPatterns($updated));

        return $pattern;
    }

    public function toggleRecurringPattern(
        FacilityId $facilityId,
        AuthenticatedActorInterface $actor,
        string $patternId,
    ): RecurringPatternRecord {
        [, $snapshot, $config] = $this->loadMutableContext($facilityId);

        $toggled = null;
        $updated = [];
        foreach ($config->recurringPatterns as $pattern) {
            if ($pattern->id === $patternId) {
                $this->requireEditableStaff($snapshot, $actor, $pattern->staffId);
                $toggled = new RecurringPatternRecord(
                    id: $pattern->id,
                    name: $pattern->name,
                    staffId: $pattern->staffId,
                    days: $pattern->days,
                    isActive: !$pattern->isActive,
                );
                $updated[] = $toggled;
            } else {
                $updated[] = $pattern;
            }
        }

        if ($toggled === null) {
            throw new \InvalidArgumentException('Wiederkehrendes Muster wurde nicht gefunden.');
        }

        $this->persistAutomationConfig($snapshot, $config->withRecurringPatterns($updated));

        return $toggled;
    }

    public function deleteRecurringPattern(
        FacilityId $facilityId,
        AuthenticatedActorInterface $actor,
        string $patternId,
    ): void {
        [, $snapshot, $config] = $this->loadMutableContext($facilityId);

        foreach ($config->recurringPatterns as $pattern) {
            if ($pattern->id === $patternId) {
                $this->requireEditableStaff($snapshot, $actor, $pattern->staffId);
            }
        }

        $remaining = array_values(array_filter(
            $config->recurringPatterns,
            static fn (RecurringPatternRecord $pattern): bool => $pattern->id !== $patternId,
        ));

        $this->persistAutomationConfig($snapshot, $config->withRecurringPatterns($remaining));
    }

    public function applyRecurringPatterns(
        FacilityId $facilityId,
        AuthenticatedActorInterface $actor,
        ?string $patternId,
        int $fromWeek,
        int $toWeek,
        ApplyConflictMode $conflictMode,
    ): AutomationApplySummary {
        [, $snapshot, $config] = $this->loadMutableContext($facilityId);

        $patterns = $config->recurringPatterns;
        if ($patternId !== null && trim($patternId) !== '') {
            $patterns = array_values(array_filter(
                $patterns,
                static fn (RecurringPatternRecord $pattern): bool => $pattern->id === $patternId,
            ));
            if ($patterns === []) {
                throw new \InvalidArgumentException('Wiederkehrendes Muster wurde nicht gefunden.');
            }
        }

        $result = $this->applicationEngine->applyRecurringPatterns(
            snapshot: $snapshot,
            patterns: $patterns,
            fromWeek: $fromWeek,
            toWeek: $toWeek,
            conflictMode: $conflictMode,
            allowedAreaIds: $this->accessPolicy->allowedAreaIdsForActor($actor),
            outgoingSecondmentsByStaff: $this->loadOutgoingSecondmentsByStaff($facilityId, $snapshot->planningYear, $fromWeek, $toWeek),
        );

        $this->persistChangedWeeks($snapshot, $result->snapshot);

        return $result->summary;
    }

    /**
     * @param list<int>     $weekdays
     * @param list<StaffId> $participantStaffIds
     */
    public function saveRollingRotation(
        FacilityId $facilityId,
        AuthenticatedActorInterface $actor,
        ?string $id,
        string $name,
        ?string $shiftTypeId,
        array $weekdays,
        ?string $startTime,
        ?string $endTime,
        string $dayNote,
        array $participantStaffIds,
        int $anchorWeek,
        int $rotationIntervalWeeks,
        bool $isActive = true,
        int $anchorYear = 0,
    ): RollingRotationRecord {
        [, $snapshot, $config] = $this->loadMutableContext($facilityId);

        foreach ($participantStaffIds as $participantStaffId) {
            $this->requireEditableStaff($snapshot, $actor, $participantStaffId);
        }

        $resolvedShiftTypeId = ($shiftTypeId !== null && trim($shiftTypeId) !== '') ? trim($shiftTypeId) : null;
        if ($resolvedShiftTypeId !== null) {
            $shiftType = $config->findShiftTypeById($resolvedShiftTypeId);
            if ($shiftType === null) {
                throw new \InvalidArgumentException('Ausgewaehlter Schichttyp wurde nicht gefunden.');
            }
            $start = ($startTime !== null && trim($startTime) !== '')
                ? TimeOfDay::fromString($startTime)
                : new TimeOfDay($shiftType->startHour, $shiftType->startMinute);
            $end = ($endTime !== null && trim($endTime) !== '')
                ? TimeOfDay::fromString($endTime)
                : new TimeOfDay($shiftType->endHour, $shiftType->endMinute);
        } else {
            if ($startTime === null || trim($startTime) === '' || $endTime === null || trim($endTime) === '') {
                throw new \InvalidArgumentException('Bitte Start- und Endzeit oder einen Schichttyp angeben.');
            }
            $start = TimeOfDay::fromString($startTime);
            $end = TimeOfDay::fromString($endTime);
        }

        $trimmedId = $id !== null ? trim($id) : '';
        $recordId = $trimmedId !== '' ? $trimmedId : $this->idGenerator->generateUuidV7();

        $rotation = new RollingRotationRecord(
            id: $recordId,
            name: $name,
            shiftTypeId: $resolvedShiftTypeId,
            weekdays: $weekdays,
            startHour: $start->hour,
            startMinute: $start->minute,
            endHour: $end->hour,
            endMinute: $end->minute,
            dayNote: $dayNote,
            participantStaffIds: $participantStaffIds,
            anchorWeek: $anchorWeek,
            rotationIntervalWeeks: $rotationIntervalWeeks,
            isActive: $isActive,
            anchorYear: $anchorYear > 0 ? $anchorYear : $snapshot->planningYear,
        );

        $updated = [];
        $replaced = false;
        foreach ($config->rollingRotations as $existing) {
            if ($existing->id === $rotation->id) {
                $updated[] = $rotation;
                $replaced = true;
            } else {
                $updated[] = $existing;
            }
        }
        if (!$replaced) {
            $updated[] = $rotation;
        }

        $this->persistAutomationConfig($snapshot, $config->withRollingRotations($updated));

        return $rotation;
    }

    public function saveDefaultPlanningMode(
        FacilityId $facilityId,
        AutoPlanningMode $planningMode,
    ): AutoPlanningMode {
        [, $snapshot, $config] = $this->loadMutableContext($facilityId);
        $this->persistAutomationConfig($snapshot, $config->withDefaultPlanningMode($planningMode));

        return $planningMode;
    }

    public function toggleRollingRotation(
        FacilityId $facilityId,
        AuthenticatedActorInterface $actor,
        string $rotationId,
    ): RollingRotationRecord {
        [, $snapshot, $config] = $this->loadMutableContext($facilityId);

        $toggled = null;
        $updated = [];
        foreach ($config->rollingRotations as $rotation) {
            if ($rotation->id === $rotationId) {
                foreach ($rotation->participantStaffIds as $staffId) {
                    $this->requireEditableStaff($snapshot, $actor, $staffId);
                }
                $toggled = new RollingRotationRecord(
                    id: $rotation->id,
                    name: $rotation->name,
                    shiftTypeId: $rotation->shiftTypeId,
                    weekdays: $rotation->weekdays,
                    startHour: $rotation->startHour,
                    startMinute: $rotation->startMinute,
                    endHour: $rotation->endHour,
                    endMinute: $rotation->endMinute,
                    dayNote: $rotation->dayNote,
                    participantStaffIds: $rotation->participantStaffIds,
                    anchorWeek: $rotation->anchorWeek,
                    rotationIntervalWeeks: $rotation->rotationIntervalWeeks,
                    isActive: !$rotation->isActive,
                );
                $updated[] = $toggled;
            } else {
                $updated[] = $rotation;
            }
        }

        if ($toggled === null) {
            throw new \InvalidArgumentException('Rollender Dienst wurde nicht gefunden.');
        }

        $this->persistAutomationConfig($snapshot, $config->withRollingRotations($updated));

        return $toggled;
    }

    public function deleteRollingRotation(
        FacilityId $facilityId,
        AuthenticatedActorInterface $actor,
        string $rotationId,
    ): void {
        [, $snapshot, $config] = $this->loadMutableContext($facilityId);

        foreach ($config->rollingRotations as $rotation) {
            if ($rotation->id === $rotationId) {
                foreach ($rotation->participantStaffIds as $staffId) {
                    $this->requireEditableStaff($snapshot, $actor, $staffId);
                }
            }
        }

        $remaining = array_values(array_filter(
            $config->rollingRotations,
            static fn (RollingRotationRecord $rotation): bool => $rotation->id !== $rotationId,
        ));

        $this->persistAutomationConfig($snapshot, $config->withRollingRotations($remaining));
    }

    public function applyRollingRotation(
        FacilityId $facilityId,
        AuthenticatedActorInterface $actor,
        string $rotationId,
        int $fromWeek,
        int $toWeek,
        ApplyConflictMode $conflictMode,
    ): AutomationApplySummary {
        [, $snapshot, $config] = $this->loadMutableContext($facilityId);

        $rotation = $config->findRollingRotationById($rotationId);
        if ($rotation === null) {
            throw new \InvalidArgumentException('Rollender Dienst wurde nicht gefunden.');
        }

        $result = $this->applicationEngine->applyRollingRotation(
            snapshot: $snapshot,
            rotation: $rotation,
            fromWeek: $fromWeek,
            toWeek: $toWeek,
            conflictMode: $conflictMode,
            allowedAreaIds: $this->accessPolicy->allowedAreaIdsForActor($actor),
            outgoingSecondmentsByStaff: $this->loadOutgoingSecondmentsByStaff($facilityId, $snapshot->planningYear, $fromWeek, $toWeek),
        );

        $this->persistChangedWeeks($snapshot, $result->snapshot);

        return $result->summary;
    }

    private function persistAutomationConfig(WorkspaceSnapshot $snapshot, AutomationConfigRecord $config): void
    {
        $scopedWriter = $this->scopedWorkspaceWriter
            ?? ($this->workspaceRepository instanceof ScopedWorkspaceWriterInterface ? $this->workspaceRepository : null);
        if ($scopedWriter !== null) {
            $scopedWriter->saveAutomationConfig($snapshot->facilityId, $snapshot->planningYear, $config);

            return;
        }

        $this->workspaceRepository->save($snapshot->withAutomationConfig($config));
    }

    private function persistChangedWeeks(WorkspaceSnapshot $before, WorkspaceSnapshot $after): void
    {
        $scopedWriter = $this->scopedWorkspaceWriter
            ?? ($this->workspaceRepository instanceof ScopedWorkspaceWriterInterface ? $this->workspaceRepository : null);
        if ($scopedWriter === null) {
            $this->workspaceRepository->save($after);

            return;
        }

        /** @var array<int, WeekScheduleRecord> $beforeByNumber */
        $beforeByNumber = [];
        foreach ($before->weeks as $week) {
            $beforeByNumber[$week->weekNumber] = $week;
        }

        /** @var array<int, WeekScheduleRecord> $afterByNumber */
        $afterByNumber = [];
        /** @var list<WeekScheduleRecord> $weeksToSave */
        $weeksToSave = [];
        foreach ($after->weeks as $week) {
            $afterByNumber[$week->weekNumber] = $week;
            if (!isset($beforeByNumber[$week->weekNumber]) || $beforeByNumber[$week->weekNumber] != $week) {
                $weeksToSave[] = $week;
            }
        }

        if ($weeksToSave !== []) {
            $scopedWriter->saveWeeks($after->facilityId, $after->planningYear, $weeksToSave);
        }

        foreach (array_keys($beforeByNumber) as $weekNumber) {
            if (!isset($afterByNumber[$weekNumber])) {
                $scopedWriter->deleteWeek($after->facilityId, $after->planningYear, $weekNumber);
            }
        }
    }

    /**
     * @return array<string, list<StaffSecondmentRecord>>
     */
    private function loadOutgoingSecondmentsByStaff(
        FacilityId $facilityId,
        int $planningYear,
        int $fromWeek,
        int $toWeek,
    ): array {
        if ($this->secondmentLookup === null) {
            return [];
        }

        $maxWeeks = IsoWeek::weeksInYear($planningYear);
        if ($fromWeek < 1 || $toWeek < 1 || $fromWeek > $maxWeeks || $toWeek > $maxWeeks || $fromWeek > $toWeek) {
            return [];
        }

        $fromIso = (new IsoWeek($planningYear, $fromWeek))->weekday(1)->format('Y-m-d');
        $toIso = (new IsoWeek($planningYear, $toWeek))->weekday(7)->format('Y-m-d');

        /** @var array<string, list<StaffSecondmentRecord>> $byStaff */
        $byStaff = [];
        foreach ($this->secondmentLookup->findActiveForSourceFacilityInRange($facilityId, $fromIso, $toIso) as $secondment) {
            $byStaff[$secondment->staffId][] = $secondment;
        }

        return $byStaff;
    }

    /**
     * @return array{0: FacilitySummary, 1: WorkspaceSnapshot, 2: AutomationConfigRecord}
     */
    private function loadMutableContext(FacilityId $facilityId): array
    {
        $facility = $this->requireFacility($facilityId);
        $snapshot = $this->workspaceRepository->load($facility->id, $facility->planningYear);
        if ($snapshot === null) {
            throw WorkspaceNotLoadedException::forFacilityYear($facility->id, $facility->planningYear);
        }

        $config = $snapshot->automationConfig ?? AutomationConfigRecord::withDefaultShiftTypes($this->idGenerator);

        return [$facility, $snapshot, $config];
    }

    private function requireFacility(FacilityId $facilityId): FacilitySummary
    {
        $facility = $this->facilityDirectory->findSummaryById($facilityId);
        if ($facility === null) {
            throw new \InvalidArgumentException(sprintf('Einrichtung "%s" wurde nicht gefunden.', $facilityId->toString()));
        }

        return $facility;
    }

    private function assertAreaBelongsToFacility(FacilityId $facilityId, AreaId $areaId): void
    {
        foreach ($this->facilityDirectory->findAreasByFacilityId($facilityId) as $area) {
            if ($area->id->equals($areaId)) {
                return;
            }
        }

        throw new \InvalidArgumentException(sprintf('Der gewaehlte Bereich "%s" gehoert nicht zu dieser Einrichtung.', $areaId->toString()));
    }

    private function requireEditableStaff(
        WorkspaceSnapshot $snapshot,
        AuthenticatedActorInterface $actor,
        StaffId $staffId,
    ): StaffMemberRecord {
        foreach ($snapshot->staffMembers as $member) {
            if ($member->id->equals($staffId)) {
                if (!$this->accessPolicy->isStaffEditableByActor($actor, $member)) {
                    throw new AutomationAccessDeniedException(sprintf('Keine Berechtigung fuer Mitarbeitenden "%s" in diesem Bereich.', $member->displayName));
                }

                return $member;
            }
        }

        throw new \InvalidArgumentException(sprintf('Mitarbeitender "%s" wurde nicht gefunden.', $staffId->toString()));
    }

    private function findWeekSchedule(WorkspaceSnapshot $snapshot, int $weekNumber): WeekScheduleRecord
    {
        foreach ($snapshot->weeks as $week) {
            if ($week->weekNumber === $weekNumber) {
                return $week;
            }
        }

        return new WeekScheduleRecord($weekNumber);
    }
}
