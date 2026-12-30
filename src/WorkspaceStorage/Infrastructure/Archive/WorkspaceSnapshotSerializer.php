<?php

declare(strict_types=1);

namespace App\WorkspaceStorage\Infrastructure\Archive;

use App\Contracts\Automation\AutoPlanningMode;
use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\CustomKitaRoleDefinition;
use App\Contracts\Facility\CustomQualificationDefinition;
use App\Contracts\Facility\FacilityAreaSummary;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Workspace\AutomationConfigRecord;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\DayEventRecord;
use App\Contracts\Workspace\DayEventTemplateRecord;
use App\Contracts\Workspace\EmployeeSchedulingProfileRecord;
use App\Contracts\Workspace\EmployeeShiftAllowanceRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\FairnessLimitRuleRecord;
use App\Contracts\Workspace\FairnessPolicyRecord;
use App\Contracts\Workspace\InvalidWorkspaceArchiveException;
use App\Contracts\Workspace\OvertimeCreditRecord;
use App\Contracts\Workspace\PlanningCellState;
use App\Contracts\Workspace\PublishedWeekSnapshot;
use App\Contracts\Workspace\RecurringPatternRecord;
use App\Contracts\Workspace\RollingRotationRecord;
use App\Contracts\Workspace\RollingRulePeriod;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\ShiftTypeRecord;
use App\Contracts\Workspace\StaffingRuleRecord;
use App\Contracts\Workspace\StaffingRuleScopeMode;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\StaffQualification;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WeekTemplateRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\Contracts\Workspace\WorkspaceYearData;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\ScheduleCodeCounter;
use App\SharedKernel\Domain\ScheduleCodeDefinition;
use App\SharedKernel\Domain\ScheduleCodeEffect;
use App\SharedKernel\Domain\ScheduleCodeOrigin;
use App\SharedKernel\Domain\StaffId;

final readonly class WorkspaceSnapshotSerializer
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(WorkspaceSnapshot $snapshot): array
    {
        $payload = [
            'schema_version' => $snapshot->schemaVersion,
            'facility_id' => $snapshot->facilityId->toString(),
            'planning_year' => $snapshot->planningYear,
            'facility_name' => $snapshot->facilityName,
            'facility_type' => $snapshot->facilityType,
            'break_calculation_setting' => $snapshot->breakCalculationSetting->value,
            'areas' => array_map(
                static fn (FacilityAreaSummary $area): array => [
                    'id' => $area->id->toString(),
                    'name' => $area->name,
                    'sort_order' => $area->sortOrder,
                ],
                $snapshot->areas,
            ),
            'staff_members' => array_map(
                $this->staffMemberToArray(...),
                $snapshot->staffMembers,
            ),
            'weeks' => array_map(
                $this->weekToArray(...),
                $snapshot->weeks,
            ),
            'automation' => $snapshot->automationConfig !== null
                ? $this->automationConfigToArray($snapshot->automationConfig)
                : null,
            'custom_qualifications' => array_map(
                static fn (CustomQualificationDefinition $item): array => [
                    'code' => $item->code,
                    'name' => $item->name,
                    'default_counts_as_qualified_specialist' => $item->defaultCountsAsQualifiedSpecialist,
                ],
                $snapshot->customQualifications,
            ),
            'custom_kita_roles' => array_map(
                static fn (CustomKitaRoleDefinition $item): array => [
                    'code' => $item->code,
                    'name' => $item->name,
                ],
                $snapshot->customKitaRoles,
            ),
            'overtime_credits' => array_map(
                $this->overtimeCreditToArray(...),
                $snapshot->overtimeCredits,
            ),
            'schedule_code_templates' => array_map(
                static fn (ScheduleCodeDefinition $template): array => [
                    'id' => $template->id,
                    'code' => $template->code,
                    'aliases' => $template->aliases,
                    'full_name' => $template->fullName,
                    'effect' => $template->effect->value,
                    'counter' => $template->counter->value,
                    'counter_delta' => $template->counterDelta,
                    'absence_fraction' => $template->absenceFraction,
                    'is_sensitive' => $template->isSensitive,
                    'text_color_hex' => $template->textColorHex,
                    'badge_background_hex' => $template->badgeBackgroundHex,
                    'sort_order' => $template->sortOrder,
                    'is_active' => $template->isActive,
                    'requestable_on_absence_hub' => $template->requestableOnAbsenceHub,
                    'show_in_annual_summary' => $template->showInAnnualSummary,
                ],
                $snapshot->scheduleCodeTemplates,
            ),
        ];

        if ($snapshot->additionalYears !== []) {
            $additionalYearsPayload = [];
            foreach ($snapshot->additionalYears as $year => $yearData) {
                $additionalYearsPayload[(string) $year] = [
                    'planning_year' => $yearData->planningYear,
                    'staff_members' => array_map(
                        $this->staffMemberToArray(...),
                        $yearData->staffMembers,
                    ),
                    'weeks' => array_map(
                        $this->weekToArray(...),
                        $yearData->weeks,
                    ),
                    'automation' => $yearData->automationConfig !== null
                        ? $this->automationConfigToArray($yearData->automationConfig)
                        : null,
                    'overtime_credits' => array_map(
                        $this->overtimeCreditToArray(...),
                        $yearData->overtimeCredits,
                    ),
                ];
            }
            $payload['additional_years'] = $additionalYearsPayload;
        }

        return $payload;
    }

    /**
     * @param array<mixed, mixed> $data
     */
    public function fromArray(array $data): WorkspaceSnapshot
    {
        try {
            $schemaVersion = $this->requireString($data, 'schema_version');
            $facilityId = FacilityId::fromString($this->requireString($data, 'facility_id'));
            $planningYear = $this->requireInt($data, 'planning_year');
            $facilityName = $this->requireString($data, 'facility_name');

            $facilityTypeRaw = $this->requireString($data, 'facility_type');
            $facilityType = FacilityType::normalizeCode($facilityTypeRaw);
            if ($facilityType === '' || mb_strlen($facilityType) > 64) {
                throw new InvalidWorkspaceArchiveException(sprintf('Ungueltiger Einrichtungstyp "%s".', $facilityTypeRaw));
            }

            $breakSettingRaw = $this->requireString($data, 'break_calculation_setting');
            $breakSetting = BreakCalculationSetting::tryFrom($breakSettingRaw);
            if ($breakSetting === null) {
                throw new InvalidWorkspaceArchiveException(sprintf('Ungueltige Pausenberechnung "%s".', $breakSettingRaw));
            }

            $areasRaw = $this->requireList($data, 'areas');
            $areas = [];
            foreach ($areasRaw as $index => $areaRaw) {
                if (!is_array($areaRaw)) {
                    throw new InvalidWorkspaceArchiveException(sprintf('Bereichseintrag #%d ist ungueltig.', $index));
                }

                $areas[] = new FacilityAreaSummary(
                    id: AreaId::fromString($this->requireString($areaRaw, 'id')),
                    facilityId: $facilityId,
                    name: $this->requireString($areaRaw, 'name'),
                    sortOrder: $this->requireInt($areaRaw, 'sort_order'),
                );
            }

            $staffRaw = $this->requireList($data, 'staff_members');
            $staffMembers = $this->staffMembersFromList($staffRaw);

            $weeksRaw = $this->requireList($data, 'weeks');
            $weeks = $this->weeksFromList($weeksRaw);

            $automationConfig = null;
            if (array_key_exists('automation', $data) && $data['automation'] !== null) {
                if (!is_array($data['automation'])) {
                    throw new InvalidWorkspaceArchiveException('Feld "automation" muss ein Objekt oder null sein.');
                }
                $automationConfig = $this->automationConfigFromArray($data['automation']);
            }

            $customQualifications = [];
            foreach ($this->optionalList($data, 'custom_qualifications') as $index => $qualRaw) {
                if (!is_array($qualRaw)) {
                    throw new InvalidWorkspaceArchiveException(sprintf('Eigene Qualifikation #%d ist ungueltig.', $index));
                }
                $customQualifications[] = new CustomQualificationDefinition(
                    code: $this->requireString($qualRaw, 'code'),
                    name: $this->requireString($qualRaw, 'name'),
                    defaultCountsAsQualifiedSpecialist: $this->optionalBool($qualRaw, 'default_counts_as_qualified_specialist', false),
                );
            }

            $customKitaRoles = [];
            foreach ($this->optionalList($data, 'custom_kita_roles') as $index => $roleRaw) {
                if (!is_array($roleRaw)) {
                    throw new InvalidWorkspaceArchiveException(sprintf('Eigene Kita-Zusatzfunktion #%d ist ungueltig.', $index));
                }
                $customKitaRoles[] = new CustomKitaRoleDefinition(
                    code: $this->requireString($roleRaw, 'code'),
                    name: $this->requireString($roleRaw, 'name'),
                );
            }

            $overtimeCredits = $this->overtimeCreditsFromList(
                $this->optionalList($data, 'overtime_credits'),
                $facilityId->toString(),
            );

            $scheduleCodeTemplates = [];
            foreach ($this->optionalList($data, 'schedule_code_templates') as $index => $tplRaw) {
                if (!is_array($tplRaw)) {
                    throw new InvalidWorkspaceArchiveException(sprintf('Notiz-/Code-Vorlage #%d ist ungueltig.', $index));
                }

                $effectRaw = $this->requireString($tplRaw, 'effect');
                $effect = ScheduleCodeEffect::tryFrom($effectRaw);
                if ($effect === null) {
                    throw new InvalidWorkspaceArchiveException(sprintf('Ungueltige Wirkung "%s" in Notiz-/Code-Vorlage #%d.', $effectRaw, $index));
                }

                $counterRaw = $this->optionalString($tplRaw, 'counter') ?? ScheduleCodeCounter::None->value;
                $counter = ScheduleCodeCounter::tryFrom($counterRaw);
                if ($counter === null) {
                    throw new InvalidWorkspaceArchiveException(sprintf('Ungueltiger Zaehler "%s" in Notiz-/Code-Vorlage #%d.', $counterRaw, $index));
                }

                $aliases = [];
                foreach ($this->optionalList($tplRaw, 'aliases') as $aliasRaw) {
                    if (is_string($aliasRaw) && trim($aliasRaw) !== '') {
                        $aliases[] = trim($aliasRaw);
                    }
                }

                $scheduleCodeTemplates[] = new ScheduleCodeDefinition(
                    id: $this->requireString($tplRaw, 'id'),
                    code: $this->requireString($tplRaw, 'code'),
                    fullName: $this->requireString($tplRaw, 'full_name'),
                    effect: $effect,
                    counter: $counter,
                    counterDelta: $this->optionalFloat($tplRaw, 'counter_delta') ?? 0.0,
                    absenceFraction: $this->optionalFloat($tplRaw, 'absence_fraction') ?? 0.0,
                    isSensitive: $this->optionalBool($tplRaw, 'is_sensitive', false),
                    textColorHex: $this->optionalString($tplRaw, 'text_color_hex'),
                    badgeBackgroundHex: $this->optionalString($tplRaw, 'badge_background_hex'),
                    origin: ScheduleCodeOrigin::Facility,
                    sortOrder: $this->optionalInt($tplRaw, 'sort_order') ?? 0,
                    isActive: $this->optionalBool($tplRaw, 'is_active', true),
                    aliases: $aliases,
                    requestableOnAbsenceHub: $this->optionalBool($tplRaw, 'requestable_on_absence_hub', false),
                    showInAnnualSummary: $this->optionalBool($tplRaw, 'show_in_annual_summary', false),
                );
            }

            /** @var array<int, WorkspaceYearData> $additionalYears */
            $additionalYears = [];
            if (array_key_exists('additional_years', $data) && $data['additional_years'] !== null) {
                if (!is_array($data['additional_years'])) {
                    throw new InvalidWorkspaceArchiveException('Feld "additional_years" muss ein Objekt sein.');
                }

                foreach ($data['additional_years'] as $yearKey => $bucketRaw) {
                    if (!is_array($bucketRaw)) {
                        throw new InvalidWorkspaceArchiveException(sprintf('Zusatzjahr "%s" ist ungueltig.', (string) $yearKey));
                    }

                    $bucketYear = array_key_exists('planning_year', $bucketRaw)
                        ? $this->requireInt($bucketRaw, 'planning_year')
                        : (int) $yearKey;
                    $bucketStaff = $this->staffMembersFromList($this->optionalList($bucketRaw, 'staff_members'));
                    $bucketWeeks = $this->weeksFromList($this->optionalList($bucketRaw, 'weeks'));
                    $bucketCredits = $this->overtimeCreditsFromList(
                        $this->optionalList($bucketRaw, 'overtime_credits'),
                        $facilityId->toString(),
                    );
                    $bucketAutomation = null;
                    if (array_key_exists('automation', $bucketRaw) && $bucketRaw['automation'] !== null) {
                        if (!is_array($bucketRaw['automation'])) {
                            throw new InvalidWorkspaceArchiveException(sprintf('Feld "automation" in Zusatzjahr %d muss ein Objekt oder null sein.', $bucketYear));
                        }
                        $bucketAutomation = $this->automationConfigFromArray($bucketRaw['automation']);
                    }

                    $additionalYears[$bucketYear] = new WorkspaceYearData(
                        planningYear: $bucketYear,
                        staffMembers: $bucketStaff,
                        weeks: $bucketWeeks,
                        automationConfig: $bucketAutomation,
                        overtimeCredits: $bucketCredits,
                    );
                }
            }

            return new WorkspaceSnapshot(
                facilityId: $facilityId,
                planningYear: $planningYear,
                facilityName: $facilityName,
                facilityType: $facilityType,
                breakCalculationSetting: $breakSetting,
                areas: $areas,
                staffMembers: $staffMembers,
                weeks: $weeks,
                schemaVersion: $schemaVersion,
                automationConfig: $automationConfig,
                customQualifications: $customQualifications,
                customKitaRoles: $customKitaRoles,
                additionalYears: $additionalYears,
                overtimeCredits: $overtimeCredits,
                scheduleCodeTemplates: $scheduleCodeTemplates,
            );
        } catch (\InvalidArgumentException $exception) {
            throw new InvalidWorkspaceArchiveException($exception->getMessage(), 0, $exception);
        }
    }

    /**
     * @param array<int, DayEntryRecord> $days
     *
     * @return array<int, array<string, mixed>>
     */
    public function daysToArray(array $days): array
    {
        $serialized = [];
        foreach ($days as $dayOfWeek => $day) {
            $item = [
                'day_of_week' => $day->dayOfWeek,
                'block1' => $day->block1 !== null ? $this->blockToArray($day->block1) : null,
                'block2' => $day->block2 !== null ? $this->blockToArray($day->block2) : null,
                'day_note' => $day->dayNote,
                'manual_break_correction_minutes' => $day->manualBreakCorrectionMinutes,
                'manual_overtime_correction_decimal' => $day->manualOvertimeCorrectionDecimal,
                'manual_overtime_correction_minutes' => $day->manualOvertimeCorrectionMinutes,
                'weekly_hours_override' => $day->weeklyHoursOverride,
                'timesheet_remark_override' => $day->timesheetRemarkOverride,
            ];

            if ($day->additionalBlocks !== []) {
                $item['additional_blocks'] = array_map(
                    $this->blockToArray(...),
                    $day->additionalBlocks,
                );
            }
            if ($day->actualBlock1 !== null) {
                $item['actual_block1'] = $this->blockToArray($day->actualBlock1);
            }
            if ($day->actualBlock2 !== null) {
                $item['actual_block2'] = $this->blockToArray($day->actualBlock2);
            }
            if ($day->actualAdditionalBlocks !== []) {
                $item['actual_additional_blocks'] = array_map(
                    $this->blockToArray(...),
                    $day->actualAdditionalBlocks,
                );
            }
            if ($day->actualBreakCorrectionMinutes !== null) {
                $item['actual_break_correction_minutes'] = $day->actualBreakCorrectionMinutes;
            }
            if ($day->actualCorrectionReason !== null) {
                $item['actual_correction_reason'] = $day->actualCorrectionReason;
            }
            if ($day->actualRecordedByDisplayName !== null) {
                $item['actual_recorded_by_display_name'] = $day->actualRecordedByDisplayName;
            }
            if ($day->employeeTimesheetNote !== null) {
                $item['employee_timesheet_note'] = $day->employeeTimesheetNote;
            }
            if ($day->autoGenerated) {
                $item['auto_generated'] = true;
            }
            if ($day->planningState !== PlanningCellState::Manual || $day->hasPlannedContent()) {
                $item['planning_status'] = $day->planningState->value;
            }
            if ($day->isFlextimeDay) {
                $item['is_flextime_day'] = true;
                if ($day->flextimeLabel !== '') {
                    $item['flextime_label'] = $day->flextimeLabel;
                }
            }
            if ($day->dayEvents !== []) {
                $item['day_events'] = array_map(
                    static fn (DayEventRecord $event): array => [
                        'id' => $event->id,
                        'template_id' => $event->templateId,
                        'code' => $event->code,
                        'title' => $event->title,
                        'start_hour' => $event->startHour,
                        'start_minute' => $event->startMinute,
                        'end_hour' => $event->endHour,
                        'end_minute' => $event->endMinute,
                        'counts_in_group_coverage' => $event->countsInGroupCoverage,
                        'target_area_id' => $event->targetAreaId?->toString(),
                        'note' => $event->note,
                        'private_note' => $event->privateNote,
                        'entered_by_employee' => $event->enteredByEmployee,
                        'created_by_display_name' => $event->createdByDisplayName,
                    ],
                    $day->dayEvents,
                );
            }

            $serialized[$dayOfWeek] = $item;
        }

        return $serialized;
    }

    /**
     * @param array<mixed, mixed> $rawDays
     *
     * @return array<int, DayEntryRecord>
     */
    public function daysFromArray(array $rawDays): array
    {
        $days = [];
        foreach ($rawDays as $dayRaw) {
            if (!is_array($dayRaw)) {
                throw new InvalidWorkspaceArchiveException('Tageseintrag ist ungueltig.');
            }

            $dayEvents = [];
            foreach ($this->optionalList($dayRaw, 'day_events') as $eventIndex => $eventRaw) {
                if (!is_array($eventRaw)) {
                    throw new InvalidWorkspaceArchiveException(sprintf('Tagesereignis #%d ist ungueltig.', $eventIndex));
                }
                $targetAreaRaw = $this->optionalString($eventRaw, 'target_area_id');
                $dayEvents[] = new DayEventRecord(
                    id: $this->requireString($eventRaw, 'id'),
                    templateId: $this->optionalString($eventRaw, 'template_id'),
                    code: $this->optionalString($eventRaw, 'code') ?? 'custom',
                    title: $this->requireString($eventRaw, 'title'),
                    startHour: $this->optionalInt($eventRaw, 'start_hour'),
                    startMinute: $this->optionalInt($eventRaw, 'start_minute'),
                    endHour: $this->optionalInt($eventRaw, 'end_hour'),
                    endMinute: $this->optionalInt($eventRaw, 'end_minute'),
                    countsInGroupCoverage: $this->optionalBool($eventRaw, 'counts_in_group_coverage', false),
                    targetAreaId: $targetAreaRaw !== null ? AreaId::fromString($targetAreaRaw) : null,
                    note: $this->optionalString($eventRaw, 'note'),
                    privateNote: $this->optionalString($eventRaw, 'private_note'),
                    enteredByEmployee: $this->optionalBool($eventRaw, 'entered_by_employee', false),
                    createdByDisplayName: $this->optionalString($eventRaw, 'created_by_display_name'),
                );
            }

            $rawPlanningStatus = $this->optionalString($dayRaw, 'planning_status');
            $planningState = null;
            if ($rawPlanningStatus !== null) {
                $planningState = PlanningCellState::tryFrom($rawPlanningStatus);
                if ($planningState === null) {
                    throw new InvalidWorkspaceArchiveException(sprintf('Ungueltiger Zellstatus "%s".', $rawPlanningStatus));
                }
            }

            $dayOfWeek = $this->requireInt($dayRaw, 'day_of_week');
            $days[$dayOfWeek] = new DayEntryRecord(
                dayOfWeek: $dayOfWeek,
                block1: $this->optionalBlock($dayRaw, 'block1'),
                block2: $this->optionalBlock($dayRaw, 'block2'),
                dayNote: $this->optionalString($dayRaw, 'day_note'),
                manualBreakCorrectionMinutes: $this->requireInt($dayRaw, 'manual_break_correction_minutes'),
                manualOvertimeCorrectionDecimal: $this->requireFloat($dayRaw, 'manual_overtime_correction_decimal'),
                manualOvertimeCorrectionMinutes: $this->requireInt($dayRaw, 'manual_overtime_correction_minutes'),
                weeklyHoursOverride: $this->optionalFloat($dayRaw, 'weekly_hours_override'),
                timesheetRemarkOverride: $this->optionalString($dayRaw, 'timesheet_remark_override'),
                actualBlock1: $this->optionalBlock($dayRaw, 'actual_block1'),
                actualBlock2: $this->optionalBlock($dayRaw, 'actual_block2'),
                actualBreakCorrectionMinutes: $this->optionalInt($dayRaw, 'actual_break_correction_minutes'),
                actualCorrectionReason: $this->optionalString($dayRaw, 'actual_correction_reason'),
                actualRecordedByDisplayName: $this->optionalString($dayRaw, 'actual_recorded_by_display_name'),
                dayEvents: $dayEvents,
                additionalBlocks: $this->optionalBlockList($dayRaw, 'additional_blocks'),
                actualAdditionalBlocks: $this->optionalBlockList($dayRaw, 'actual_additional_blocks'),
                employeeTimesheetNote: $this->optionalString($dayRaw, 'employee_timesheet_note'),
                autoGenerated: $this->optionalBool($dayRaw, 'auto_generated', false),
                isFlextimeDay: $this->optionalBool($dayRaw, 'is_flextime_day', false),
                flextimeLabel: $this->optionalString($dayRaw, 'flextime_label') ?? '',
                planningState: $planningState,
            );
        }

        return $days;
    }

    /**
     * @return array{
     *     shift_types: list<array<string, mixed>>,
     *     staffing_rules: list<array<string, mixed>>,
     *     week_templates: list<array<string, mixed>>,
     *     recurring_patterns: list<array<string, mixed>>,
     *     rolling_rotations: list<array<string, mixed>>,
     *     employee_profiles: list<array<string, mixed>>,
     *     fairness_policy: ?array<string, mixed>,
     *     day_event_templates: list<array<string, mixed>>,
     *     default_planning_mode: string,
     * }
     */
    public function automationConfigToArray(AutomationConfigRecord $config): array
    {
        return [
            'shift_types' => array_map(
                static fn (ShiftTypeRecord $shiftType): array => [
                    'id' => $shiftType->id,
                    'code' => $shiftType->code,
                    'name' => $shiftType->name,
                    'start_hour' => $shiftType->startHour,
                    'start_minute' => $shiftType->startMinute,
                    'end_hour' => $shiftType->endHour,
                    'end_minute' => $shiftType->endMinute,
                    'sort_order' => $shiftType->sortOrder,
                ],
                $config->shiftTypes,
            ),
            'staffing_rules' => array_map(
                static fn (StaffingRuleRecord $rule): array => [
                    'id' => $rule->id,
                    'name' => $rule->name,
                    'scope_mode' => $rule->scopeMode->value,
                    'area_id' => $rule->areaId?->toString(),
                    'weekdays' => $rule->weekdays,
                    'shift_type_id' => $rule->shiftTypeId,
                    'start_hour' => $rule->startHour,
                    'start_minute' => $rule->startMinute,
                    'end_hour' => $rule->endHour,
                    'end_minute' => $rule->endMinute,
                    'min_staff' => $rule->minStaff,
                    'ideal_staff' => $rule->idealStaff,
                    'max_staff' => $rule->maxStaff,
                    'min_qualified_adults' => $rule->minQualifiedAdults,
                    'require_key_holder' => $rule->requireKeyHolder,
                    'is_active' => $rule->isActive,
                ],
                $config->staffingRules,
            ),
            'week_templates' => array_map(
                fn (WeekTemplateRecord $template): array => [
                    'id' => $template->id,
                    'name' => $template->name,
                    'description' => $template->description,
                    'rows' => array_map(
                        fn (EmployeeWeekRecord $row): array => [
                            'staff_id' => $row->staffId->toString(),
                            'weekly_work_days_override' => $row->weeklyWorkDaysOverride,
                            'extra_row_visible' => $row->extraRowVisible,
                            'days' => $this->daysToArray($row->days),
                        ],
                        $template->rows,
                    ),
                ],
                $config->weekTemplates,
            ),
            'recurring_patterns' => array_map(
                fn (RecurringPatternRecord $pattern): array => [
                    'id' => $pattern->id,
                    'name' => $pattern->name,
                    'staff_id' => $pattern->staffId->toString(),
                    'days' => $this->daysToArray($pattern->days),
                    'is_active' => $pattern->isActive,
                ],
                $config->recurringPatterns,
            ),
            'rolling_rotations' => array_map(
                static fn (RollingRotationRecord $rotation): array => [
                    'id' => $rotation->id,
                    'name' => $rotation->name,
                    'shift_type_id' => $rotation->shiftTypeId,
                    'weekdays' => $rotation->weekdays,
                    'start_hour' => $rotation->startHour,
                    'start_minute' => $rotation->startMinute,
                    'end_hour' => $rotation->endHour,
                    'end_minute' => $rotation->endMinute,
                    'day_note' => $rotation->dayNote,
                    'participant_staff_ids' => array_map(
                        static fn (StaffId $staffId): string => $staffId->toString(),
                        $rotation->participantStaffIds,
                    ),
                    'anchor_week' => $rotation->anchorWeek,
                    'anchor_year' => $rotation->anchorYear,
                    'rotation_interval_weeks' => $rotation->rotationIntervalWeeks,
                    'is_active' => $rotation->isActive,
                ],
                $config->rollingRotations,
            ),
            'employee_profiles' => array_map(
                fn (EmployeeSchedulingProfileRecord $profile): array => [
                    'staff_id' => $profile->staffId->toString(),
                    'auto_schedule_enabled' => $profile->autoScheduleEnabled,
                    'allowed_weekdays' => $profile->allowedWeekdays,
                    'earliest_start_hour' => $profile->earliestStartHour,
                    'earliest_start_minute' => $profile->earliestStartMinute,
                    'latest_end_hour' => $profile->latestEndHour,
                    'latest_end_minute' => $profile->latestEndMinute,
                    'preferred_start_hour' => $profile->preferredStartHour,
                    'preferred_start_minute' => $profile->preferredStartMinute,
                    'allow_secondary_areas' => $profile->allowSecondaryAreas,
                    'assigned_rule_template_ids' => $profile->assignedRuleTemplateIds,
                    'shift_allowances' => array_map(
                        fn (EmployeeShiftAllowanceRecord $allowance): array => [
                            'shift_type_id' => $allowance->shiftTypeId,
                            'allowed_weekdays' => $allowance->allowedWeekdays,
                            'preferred_weekdays' => $allowance->preferredWeekdays,
                            'min_per_week' => $allowance->minPerWeek,
                            'target_per_week' => $allowance->targetPerWeek,
                            'max_per_week' => $allowance->maxPerWeek,
                            'max_per_month' => $allowance->maxPerMonth,
                            'max_per_weekday_in_month' => $this->weekdayIntMapToArray($allowance->maxPerWeekdayInMonth),
                            'rolling_limit_count' => $allowance->rollingLimitCount,
                            'rolling_limit_period' => $allowance->rollingLimitPeriod?->toArray(),
                        ],
                        $profile->shiftAllowances,
                    ),
                ],
                $config->employeeProfiles,
            ),
            'fairness_policy' => $config->fairnessPolicy !== null ? [
                'default_target_late_shifts_per_week' => $config->fairnessPolicy->defaultTargetLateShiftsPerWeek,
                'default_max_late_shifts_per_week' => $config->fairnessPolicy->defaultMaxLateShiftsPerWeek,
                'max_friday_late_shifts_per_rolling_weeks' => $config->fairnessPolicy->maxFridayLateShiftsPerRollingWeeks,
                'friday_late_shift_rolling_window_weeks' => $config->fairnessPolicy->fridayLateShiftRollingWindowWeeks,
                'early_shift_type_code' => $config->fairnessPolicy->earlyShiftTypeCode,
                'late_shift_type_code' => $config->fairnessPolicy->lateShiftTypeCode,
                'late_gap_shift_type_code' => $config->fairnessPolicy->lateGapShiftTypeCode,
                'enforce_min_rest_period' => $config->fairnessPolicy->enforceMinRestPeriod,
                'enforce_max_daily_work_time' => $config->fairnessPolicy->enforceMaxDailyWorkTime,
                'default_max_late_shifts_per_month' => $config->fairnessPolicy->defaultMaxLateShiftsPerMonth,
                'default_max_late_shifts_per_weekday_in_month' => $this->weekdayIntMapToArray($config->fairnessPolicy->defaultMaxLateShiftsPerWeekdayInMonth),
                'default_max_early_shifts' => $config->fairnessPolicy->defaultMaxEarlyShifts,
                'default_early_shift_period' => $config->fairnessPolicy->defaultEarlyShiftPeriod?->toArray(),
                'default_max_late_shifts_limit' => $config->fairnessPolicy->defaultMaxLateShiftsLimit,
                'default_late_shift_period' => $config->fairnessPolicy->defaultLateShiftPeriod?->toArray(),
                'friday_late_shift_period' => $config->fairnessPolicy->fridayLateShiftPeriod?->toArray(),
                'limit_rules' => $config->fairnessPolicy->limitRules !== null
                    ? array_map(
                        static fn (FairnessLimitRuleRecord $rule): array => $rule->toArray(),
                        $config->fairnessPolicy->limitRules,
                    )
                    : null,
            ] : null,
            'day_event_templates' => array_map(
                static fn (DayEventTemplateRecord $template): array => [
                    'id' => $template->id,
                    'code' => $template->code,
                    'name' => $template->name,
                    'counts_in_group_coverage' => $template->countsInGroupCoverage,
                    'requires_target_area' => $template->requiresTargetArea,
                    'allow_employee_self_entry' => $template->allowEmployeeSelfEntry,
                    'supports_private_note' => $template->supportsPrivateNote,
                    'sort_order' => $template->sortOrder,
                    'is_active' => $template->isActive,
                ],
                $config->dayEventTemplates,
            ),
            'default_planning_mode' => $config->defaultPlanningMode->value,
        ];
    }

    /**
     * @param array<mixed, mixed> $data
     */
    public function automationConfigFromArray(array $data): AutomationConfigRecord
    {
        $shiftTypes = [];
        foreach ($this->optionalList($data, 'shift_types') as $index => $raw) {
            if (!is_array($raw)) {
                throw new InvalidWorkspaceArchiveException(sprintf('Schichttyp #%d ist ungueltig.', $index));
            }
            $shiftTypes[] = new ShiftTypeRecord(
                id: $this->requireString($raw, 'id'),
                code: $this->requireString($raw, 'code'),
                name: $this->requireString($raw, 'name'),
                startHour: $this->requireInt($raw, 'start_hour'),
                startMinute: $this->requireInt($raw, 'start_minute'),
                endHour: $this->requireInt($raw, 'end_hour'),
                endMinute: $this->requireInt($raw, 'end_minute'),
                sortOrder: $this->optionalInt($raw, 'sort_order') ?? 0,
            );
        }

        $staffingRules = [];
        foreach ($this->optionalList($data, 'staffing_rules') as $index => $raw) {
            if (!is_array($raw)) {
                throw new InvalidWorkspaceArchiveException(sprintf('Besetzungsregel #%d ist ungueltig.', $index));
            }
            $areaIdRaw = $this->optionalString($raw, 'area_id');
            $scopeModeRaw = $this->optionalString($raw, 'scope_mode');
            $scopeMode = null;
            if ($scopeModeRaw !== null) {
                $scopeMode = StaffingRuleScopeMode::tryFrom($scopeModeRaw);
                if ($scopeMode === null) {
                    throw new InvalidWorkspaceArchiveException(sprintf('Ungueltiger Geltungsbereich "%s" in Besetzungsregel #%d.', $scopeModeRaw, $index));
                }
            }
            $weekdays = $this->requireIntList($raw, 'weekdays');
            $staffingRules[] = new StaffingRuleRecord(
                id: $this->requireString($raw, 'id'),
                name: $this->requireString($raw, 'name'),
                areaId: $areaIdRaw !== null ? AreaId::fromString($areaIdRaw) : null,
                weekdays: $weekdays,
                shiftTypeId: $this->optionalString($raw, 'shift_type_id'),
                startHour: $this->requireInt($raw, 'start_hour'),
                startMinute: $this->requireInt($raw, 'start_minute'),
                endHour: $this->requireInt($raw, 'end_hour'),
                endMinute: $this->requireInt($raw, 'end_minute'),
                minStaff: $this->requireInt($raw, 'min_staff'),
                idealStaff: $this->optionalInt($raw, 'ideal_staff'),
                maxStaff: $this->optionalInt($raw, 'max_staff'),
                minQualifiedAdults: $this->optionalInt($raw, 'min_qualified_adults') ?? 0,
                requireKeyHolder: $this->optionalBool($raw, 'require_key_holder', false),
                isActive: $this->optionalBool($raw, 'is_active', true),
                scopeMode: $scopeMode,
            );
        }

        $weekTemplates = [];
        foreach ($this->optionalList($data, 'week_templates') as $index => $raw) {
            if (!is_array($raw)) {
                throw new InvalidWorkspaceArchiveException(sprintf('Wochenvorlage #%d ist ungueltig.', $index));
            }
            $rows = [];
            foreach ($this->optionalList($raw, 'rows') as $rowRaw) {
                if (!is_array($rowRaw) || !array_key_exists('days', $rowRaw) || !is_array($rowRaw['days'])) {
                    throw new InvalidWorkspaceArchiveException('Vorlagenzeile ist ungueltig.');
                }
                $rows[] = new EmployeeWeekRecord(
                    staffId: StaffId::fromString($this->requireString($rowRaw, 'staff_id')),
                    days: $this->daysFromArray($rowRaw['days']),
                    weeklyWorkDaysOverride: $this->optionalInt($rowRaw, 'weekly_work_days_override'),
                    extraRowVisible: $this->optionalBool($rowRaw, 'extra_row_visible', false),
                );
            }
            $weekTemplates[] = new WeekTemplateRecord(
                id: $this->requireString($raw, 'id'),
                name: $this->requireString($raw, 'name'),
                description: $this->optionalString($raw, 'description') ?? '',
                rows: $rows,
            );
        }

        $recurringPatterns = [];
        foreach ($this->optionalList($data, 'recurring_patterns') as $index => $raw) {
            if (!is_array($raw) || !array_key_exists('days', $raw) || !is_array($raw['days'])) {
                throw new InvalidWorkspaceArchiveException(sprintf('Wiederkehrendes Muster #%d ist ungueltig.', $index));
            }
            $recurringPatterns[] = new RecurringPatternRecord(
                id: $this->requireString($raw, 'id'),
                name: $this->requireString($raw, 'name'),
                staffId: StaffId::fromString($this->requireString($raw, 'staff_id')),
                days: $this->daysFromArray($raw['days']),
                isActive: $this->optionalBool($raw, 'is_active', true),
            );
        }

        $rollingRotations = [];
        foreach ($this->optionalList($data, 'rolling_rotations') as $index => $raw) {
            if (!is_array($raw)) {
                throw new InvalidWorkspaceArchiveException(sprintf('Rollender Dienst #%d ist ungueltig.', $index));
            }
            $participants = [];
            foreach ($this->requireList($raw, 'participant_staff_ids') as $participantRaw) {
                if (!is_string($participantRaw)) {
                    throw new InvalidWorkspaceArchiveException('Ungueltige Teilnehmer-ID in rollendem Dienst.');
                }
                $participants[] = StaffId::fromString($participantRaw);
            }
            $rollingRotations[] = new RollingRotationRecord(
                id: $this->requireString($raw, 'id'),
                name: $this->requireString($raw, 'name'),
                shiftTypeId: $this->optionalString($raw, 'shift_type_id'),
                weekdays: $this->requireIntList($raw, 'weekdays'),
                startHour: $this->requireInt($raw, 'start_hour'),
                startMinute: $this->requireInt($raw, 'start_minute'),
                endHour: $this->requireInt($raw, 'end_hour'),
                endMinute: $this->requireInt($raw, 'end_minute'),
                dayNote: $this->optionalString($raw, 'day_note') ?? '',
                participantStaffIds: $participants,
                anchorWeek: $this->optionalInt($raw, 'anchor_week') ?? 1,
                rotationIntervalWeeks: $this->optionalInt($raw, 'rotation_interval_weeks') ?? 1,
                isActive: $this->optionalBool($raw, 'is_active', true),
                anchorYear: $this->optionalInt($raw, 'anchor_year') ?? 0,
            );
        }

        $employeeProfiles = [];
        foreach ($this->optionalList($data, 'employee_profiles') as $index => $raw) {
            if (!is_array($raw)) {
                throw new InvalidWorkspaceArchiveException(sprintf('Planungsprofil #%d ist ungueltig.', $index));
            }

            $allowances = [];
            foreach ($this->optionalList($raw, 'shift_allowances') as $allowanceIndex => $allowanceRaw) {
                if (!is_array($allowanceRaw)) {
                    throw new InvalidWorkspaceArchiveException(sprintf('Schichtfreigabe #%d in Planungsprofil #%d ist ungueltig.', $allowanceIndex, $index));
                }
                $allowances[] = new EmployeeShiftAllowanceRecord(
                    shiftTypeId: $this->requireString($allowanceRaw, 'shift_type_id'),
                    allowedWeekdays: $this->optionalIntList($allowanceRaw, 'allowed_weekdays'),
                    preferredWeekdays: $this->optionalIntList($allowanceRaw, 'preferred_weekdays'),
                    minPerWeek: $this->optionalInt($allowanceRaw, 'min_per_week') ?? 0,
                    targetPerWeek: $this->optionalInt($allowanceRaw, 'target_per_week') ?? 0,
                    maxPerWeek: $this->optionalInt($allowanceRaw, 'max_per_week') ?? 5,
                    maxPerMonth: $this->optionalInt($allowanceRaw, 'max_per_month'),
                    maxPerWeekdayInMonth: $this->optionalWeekdayIntMap($allowanceRaw, 'max_per_weekday_in_month'),
                    rollingLimitCount: $this->optionalInt($allowanceRaw, 'rolling_limit_count'),
                    rollingLimitPeriod: $this->optionalRollingRulePeriod($allowanceRaw, 'rolling_limit_period'),
                );
            }

            $allowedWeekdays = array_key_exists('allowed_weekdays', $raw) && $raw['allowed_weekdays'] !== null
                ? $this->requireIntList($raw, 'allowed_weekdays')
                : [1, 2, 3, 4, 5];

            $employeeProfiles[] = new EmployeeSchedulingProfileRecord(
                staffId: StaffId::fromString($this->requireString($raw, 'staff_id')),
                autoScheduleEnabled: $this->optionalBool($raw, 'auto_schedule_enabled', true),
                allowedWeekdays: $allowedWeekdays,
                earliestStartHour: $this->optionalInt($raw, 'earliest_start_hour') ?? EmployeeSchedulingProfileRecord::DEFAULT_EARLIEST_START_HOUR,
                earliestStartMinute: $this->optionalInt($raw, 'earliest_start_minute') ?? EmployeeSchedulingProfileRecord::DEFAULT_EARLIEST_START_MINUTE,
                latestEndHour: $this->optionalInt($raw, 'latest_end_hour') ?? EmployeeSchedulingProfileRecord::DEFAULT_LATEST_END_HOUR,
                latestEndMinute: $this->optionalInt($raw, 'latest_end_minute') ?? EmployeeSchedulingProfileRecord::DEFAULT_LATEST_END_MINUTE,
                preferredStartHour: $this->optionalInt($raw, 'preferred_start_hour'),
                preferredStartMinute: $this->optionalInt($raw, 'preferred_start_minute'),
                allowSecondaryAreas: $this->optionalBool($raw, 'allow_secondary_areas', true),
                shiftAllowances: $allowances,
                assignedRuleTemplateIds: $this->optionalStringList($raw, 'assigned_rule_template_ids'),
            );
        }

        $fairnessPolicy = null;
        if (array_key_exists('fairness_policy', $data) && $data['fairness_policy'] !== null) {
            if (!is_array($data['fairness_policy'])) {
                throw new InvalidWorkspaceArchiveException('Feld "fairness_policy" muss ein Objekt oder null sein.');
            }
            $fpRaw = $data['fairness_policy'];
            $limitRules = null;
            if (array_key_exists('limit_rules', $fpRaw) && $fpRaw['limit_rules'] !== null) {
                if (!is_array($fpRaw['limit_rules'])) {
                    throw new InvalidWorkspaceArchiveException('Feld "limit_rules" in "fairness_policy" muss eine Liste sein.');
                }
                $limitRules = FairnessLimitRuleRecord::fromArrayList($fpRaw['limit_rules']);
            }
            $fairnessPolicy = new FairnessPolicyRecord(
                defaultTargetLateShiftsPerWeek: $this->optionalInt($fpRaw, 'default_target_late_shifts_per_week') ?? 1,
                defaultMaxLateShiftsPerWeek: $this->optionalInt($fpRaw, 'default_max_late_shifts_per_week') ?? 2,
                maxFridayLateShiftsPerRollingWeeks: $this->optionalInt($fpRaw, 'max_friday_late_shifts_per_rolling_weeks') ?? 1,
                fridayLateShiftRollingWindowWeeks: $this->optionalInt($fpRaw, 'friday_late_shift_rolling_window_weeks') ?? 4,
                earlyShiftTypeCode: $this->optionalString($fpRaw, 'early_shift_type_code') ?? 'fruehdienst',
                lateShiftTypeCode: $this->optionalString($fpRaw, 'late_shift_type_code') ?? 'spaetdienst',
                lateGapShiftTypeCode: $this->optionalString($fpRaw, 'late_gap_shift_type_code') ?? 'spaetschicht',
                enforceMinRestPeriod: $this->optionalBool($fpRaw, 'enforce_min_rest_period', true),
                enforceMaxDailyWorkTime: $this->optionalBool($fpRaw, 'enforce_max_daily_work_time', true),
                defaultMaxLateShiftsPerMonth: $this->optionalInt($fpRaw, 'default_max_late_shifts_per_month'),
                defaultMaxLateShiftsPerWeekdayInMonth: $this->optionalWeekdayIntMap($fpRaw, 'default_max_late_shifts_per_weekday_in_month'),
                defaultMaxEarlyShifts: $this->optionalInt($fpRaw, 'default_max_early_shifts'),
                defaultEarlyShiftPeriod: $this->optionalRollingRulePeriod($fpRaw, 'default_early_shift_period'),
                defaultMaxLateShiftsLimit: $this->optionalInt($fpRaw, 'default_max_late_shifts_limit'),
                defaultLateShiftPeriod: $this->optionalRollingRulePeriod($fpRaw, 'default_late_shift_period'),
                fridayLateShiftPeriod: $this->optionalRollingRulePeriod($fpRaw, 'friday_late_shift_period'),
                limitRules: $limitRules,
            );
        }

        $dayEventTemplates = [];
        foreach ($this->optionalList($data, 'day_event_templates') as $index => $raw) {
            if (!is_array($raw)) {
                throw new InvalidWorkspaceArchiveException(sprintf('Tagesereignis-Vorlage #%d ist ungueltig.', $index));
            }
            $dayEventTemplates[] = new DayEventTemplateRecord(
                id: $this->requireString($raw, 'id'),
                code: $this->requireString($raw, 'code'),
                name: $this->requireString($raw, 'name'),
                countsInGroupCoverage: $this->optionalBool($raw, 'counts_in_group_coverage', false),
                requiresTargetArea: $this->optionalBool($raw, 'requires_target_area', false),
                allowEmployeeSelfEntry: $this->optionalBool($raw, 'allow_employee_self_entry', false),
                supportsPrivateNote: $this->optionalBool($raw, 'supports_private_note', false),
                sortOrder: $this->optionalInt($raw, 'sort_order') ?? 0,
                isActive: $this->optionalBool($raw, 'is_active', true),
            );
        }

        $rawDefaultPlanningMode = $this->optionalString($data, 'default_planning_mode');
        $defaultPlanningMode = $rawDefaultPlanningMode !== null
            ? (AutoPlanningMode::tryFrom($rawDefaultPlanningMode) ?? AutoPlanningMode::Rules)
            : AutoPlanningMode::Rules;

        return new AutomationConfigRecord(
            shiftTypes: $shiftTypes,
            staffingRules: $staffingRules,
            weekTemplates: $weekTemplates,
            recurringPatterns: $recurringPatterns,
            rollingRotations: $rollingRotations,
            employeeProfiles: $employeeProfiles,
            fairnessPolicy: $fairnessPolicy,
            dayEventTemplates: $dayEventTemplates,
            defaultPlanningMode: $defaultPlanningMode,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function staffMemberToArray(StaffMemberRecord $staff): array
    {
        return [
            'id' => $staff->id->toString(),
            'display_name' => $staff->displayName,
            'personnel_number' => $staff->personnelNumber,
            'area_id' => $staff->areaId?->toString(),
            'is_minor' => $staff->isMinor,
            'weekly_work_days' => $staff->weeklyWorkDays,
            'weekly_hours' => $staff->weeklyHours,
            'annual_leave_days' => $staff->annualLeaveDays,
            'carryover_leave_days' => $staff->carryoverLeaveDays,
            'overtime_carryover_minutes' => $staff->overtimeCarryoverMinutes,
            'azv_days' => $staff->azvDays,
            'regeneration_days' => $staff->regenerationDays,
            'sort_order' => $staff->sortOrder,
            'is_active' => $staff->isActive,
            'qualification' => $staff->qualification->value,
            'is_key_holder' => $staff->isKeyHolder,
            'secondary_area_ids' => array_map(
                static fn (AreaId $areaId): string => $areaId->toString(),
                $staff->secondaryAreaIds,
            ),
            'short_name' => $staff->shortName,
            'birth_date' => $staff->birthDate,
            'counts_as_qualified_specialist' => $staff->countsAsQualifiedSpecialist,
            'entry_date' => $staff->entryDate,
            'exit_date' => $staff->exitDate,
            'additional_leave_days' => $staff->additionalLeaveDays,
            ...StaffExtendedProfileCodec::encodeExtendedProfile($staff),
        ];
    }

    /**
     * @param list<mixed> $staffRaw
     *
     * @return list<StaffMemberRecord>
     */
    private function staffMembersFromList(array $staffRaw): array
    {
        $staffMembers = [];
        foreach ($staffRaw as $index => $memberRaw) {
            if (!is_array($memberRaw)) {
                throw new InvalidWorkspaceArchiveException(sprintf('Mitarbeitereintrag #%d ist ungueltig.', $index));
            }

            $areaIdRaw = $this->optionalString($memberRaw, 'area_id');
            $qualificationRaw = $this->optionalString($memberRaw, 'qualification');
            $qualification = StaffQualification::Fachkraft;
            if ($qualificationRaw !== null) {
                $parsedQualification = StaffQualification::tryFrom($qualificationRaw);
                if ($parsedQualification === null) {
                    throw new InvalidWorkspaceArchiveException(sprintf('Ungueltige Qualifikation "%s".', $qualificationRaw));
                }
                $qualification = $parsedQualification;
            }

            $isKeyHolder = $this->optionalBool($memberRaw, 'is_key_holder', false);
            $secondaryAreaIds = [];
            if (array_key_exists('secondary_area_ids', $memberRaw) && $memberRaw['secondary_area_ids'] !== null) {
                foreach ($this->requireList($memberRaw, 'secondary_area_ids') as $secondaryRaw) {
                    if (!is_string($secondaryRaw)) {
                        throw new InvalidWorkspaceArchiveException('Ungueltige sekundaere Bereichs-ID in "secondary_area_ids".');
                    }
                    $secondaryAreaIds[] = AreaId::fromString($secondaryRaw);
                }
            }

            $countsAsQualifiedSpecialist = null;
            if (array_key_exists('counts_as_qualified_specialist', $memberRaw) && $memberRaw['counts_as_qualified_specialist'] !== null) {
                if (!is_bool($memberRaw['counts_as_qualified_specialist'])) {
                    throw new InvalidWorkspaceArchiveException('Feld "counts_as_qualified_specialist" muss ein Wahrheitswert oder null sein.');
                }
                $countsAsQualifiedSpecialist = $memberRaw['counts_as_qualified_specialist'];
            }

            $extended = StaffExtendedProfileCodec::decodeExtendedProfile($memberRaw);

            $staffMembers[] = new StaffMemberRecord(
                id: StaffId::fromString($this->requireString($memberRaw, 'id')),
                displayName: $this->requireString($memberRaw, 'display_name'),
                personnelNumber: $this->optionalString($memberRaw, 'personnel_number'),
                areaId: $areaIdRaw !== null ? AreaId::fromString($areaIdRaw) : null,
                isMinor: $this->requireBool($memberRaw, 'is_minor'),
                weeklyWorkDays: $this->requireInt($memberRaw, 'weekly_work_days'),
                weeklyHours: $this->requireFloat($memberRaw, 'weekly_hours'),
                annualLeaveDays: $this->requireFloat($memberRaw, 'annual_leave_days'),
                carryoverLeaveDays: $this->requireFloat($memberRaw, 'carryover_leave_days'),
                overtimeCarryoverMinutes: $this->requireInt($memberRaw, 'overtime_carryover_minutes'),
                azvDays: $this->requireFloat($memberRaw, 'azv_days'),
                regenerationDays: $this->requireFloat($memberRaw, 'regeneration_days'),
                sortOrder: $this->requireInt($memberRaw, 'sort_order'),
                isActive: $this->requireBool($memberRaw, 'is_active'),
                qualification: $qualification,
                isKeyHolder: $isKeyHolder,
                secondaryAreaIds: $secondaryAreaIds,
                shortName: $this->optionalString($memberRaw, 'short_name'),
                birthDate: $this->optionalString($memberRaw, 'birth_date'),
                educationStatus: $extended['educationStatus'],
                educationSpecialization: $extended['educationSpecialization'],
                countsAsQualifiedSpecialist: $countsAsQualifiedSpecialist,
                entryDate: $this->optionalString($memberRaw, 'entry_date'),
                exitDate: $this->optionalString($memberRaw, 'exit_date'),
                contractEndDate: $extended['contractEndDate'],
                probationEndDate: $extended['probationEndDate'],
                additionalLeaveDays: $this->optionalFloat($memberRaw, 'additional_leave_days') ?? 0.0,
                contractPhases: $extended['contractPhases'],
                nonFacilityDayRule: $extended['nonFacilityDayRule'],
                kitaRoles: $extended['kitaRoles'],
                inactivePeriods: $extended['inactivePeriods'],
                qualifications: $extended['qualifications'],
                flextimeConfig: $extended['flextimeConfig'],
                remoteWorkAllowed: $extended['remoteWorkAllowed'],
                defaultDistributionMode: $extended['defaultDistributionMode'],
                defaultFixedWeekdayHours: $extended['defaultFixedWeekdayHours'],
                shiftTimeTemplates: $extended['shiftTimeTemplates'],
                isScheduledInRoster: $extended['isScheduledInRoster'],
                defaultFlexibleDailyHourPool: $extended['defaultFlexibleDailyHourPool'],
            );
        }

        return $staffMembers;
    }

    /**
     * @param list<mixed> $weeksRaw
     *
     * @return list<WeekScheduleRecord>
     */
    private function weeksFromList(array $weeksRaw): array
    {
        $weeks = [];
        foreach ($weeksRaw as $index => $weekRaw) {
            if (!is_array($weekRaw)) {
                throw new InvalidWorkspaceArchiveException(sprintf('Wocheneintrag #%d ist ungueltig.', $index));
            }

            $weeks[] = $this->weekFromArray($weekRaw);
        }

        return $weeks;
    }

    /**
     * @return array<string, mixed>
     */
    public function publishedSnapshotToArray(PublishedWeekSnapshot $snapshot): array
    {
        $notices = [];
        foreach ($snapshot->facilityDayNotices as $day => $notice) {
            $notices[(string) $day] = $notice;
        }

        return [
            'facility_day_notices' => $notices,
            'employee_rows' => array_map(
                fn (EmployeeWeekRecord $row): array => [
                    'staff_id' => $row->staffId->toString(),
                    'weekly_work_days_override' => $row->weeklyWorkDaysOverride,
                    'extra_row_visible' => $row->extraRowVisible,
                    'days' => $this->daysToArray($row->days),
                ],
                $snapshot->employeeRows,
            ),
        ];
    }

    /**
     * @param array<mixed, mixed> $raw
     */
    public function publishedSnapshotFromArray(array $raw): PublishedWeekSnapshot
    {
        if (!array_key_exists('facility_day_notices', $raw) || !is_array($raw['facility_day_notices'])) {
            throw new InvalidWorkspaceArchiveException('Feld "published_snapshot.facility_day_notices" muss ein Objekt/Array sein.');
        }

        $notices = [];
        foreach ($raw['facility_day_notices'] as $dayKey => $notice) {
            if ((!is_int($dayKey) && !ctype_digit($dayKey)) || !is_string($notice)) {
                throw new InvalidWorkspaceArchiveException('Ungueltiger Eintrag in "published_snapshot.facility_day_notices".');
            }

            $notices[(int) $dayKey] = $notice;
        }

        $rowsRaw = $this->requireList($raw, 'employee_rows');
        $rows = [];
        foreach ($rowsRaw as $rowRaw) {
            if (!is_array($rowRaw)) {
                throw new InvalidWorkspaceArchiveException('Veroeffentlichte Mitarbeiter-Wochenzeile ist ungueltig.');
            }

            if (!array_key_exists('days', $rowRaw) || !is_array($rowRaw['days'])) {
                throw new InvalidWorkspaceArchiveException('Feld "days" in veroeffentlichter Wochenzeile fehlt oder ist ungueltig.');
            }

            $rows[] = new EmployeeWeekRecord(
                staffId: StaffId::fromString($this->requireString($rowRaw, 'staff_id')),
                days: $this->daysFromArray($rowRaw['days']),
                weeklyWorkDaysOverride: $this->optionalInt($rowRaw, 'weekly_work_days_override'),
                extraRowVisible: $this->optionalBool($rowRaw, 'extra_row_visible', false),
            );
        }

        return new PublishedWeekSnapshot(
            facilityDayNotices: $notices,
            employeeRows: $rows,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function weekToArray(WeekScheduleRecord $week): array
    {
        $notices = [];
        foreach ($week->facilityDayNotices as $day => $notice) {
            $notices[(string) $day] = $notice;
        }

        return [
            'week_number' => $week->weekNumber,
            'facility_day_notices' => $notices,
            'employee_rows' => array_map(
                fn (EmployeeWeekRecord $row): array => [
                    'staff_id' => $row->staffId->toString(),
                    'weekly_work_days_override' => $row->weeklyWorkDaysOverride,
                    'extra_row_visible' => $row->extraRowVisible,
                    'days' => $this->daysToArray($row->days),
                ],
                $week->employeeRows,
            ),
            'published_at' => $week->publishedAt?->setTimezone(new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM),
            'published_by_user_id' => $week->publishedByUserId,
            'published_snapshot' => $week->publishedSnapshot !== null
                ? $this->publishedSnapshotToArray($week->publishedSnapshot)
                : null,
        ];
    }

    /**
     * @param array<mixed, mixed> $weekRaw
     */
    private function weekFromArray(array $weekRaw): WeekScheduleRecord
    {
        $weekNumber = $this->requireInt($weekRaw, 'week_number');

        if (!array_key_exists('facility_day_notices', $weekRaw) || !is_array($weekRaw['facility_day_notices'])) {
            throw new InvalidWorkspaceArchiveException('Feld "facility_day_notices" muss ein Objekt/Array sein.');
        }

        $notices = [];
        foreach ($weekRaw['facility_day_notices'] as $dayKey => $notice) {
            if ((!is_int($dayKey) && !ctype_digit($dayKey)) || !is_string($notice)) {
                throw new InvalidWorkspaceArchiveException('Ungueltiger Eintrag in "facility_day_notices".');
            }

            $notices[(int) $dayKey] = $notice;
        }

        $rowsRaw = $this->requireList($weekRaw, 'employee_rows');
        $rows = [];
        foreach ($rowsRaw as $rowRaw) {
            if (!is_array($rowRaw)) {
                throw new InvalidWorkspaceArchiveException('Mitarbeiter-Wochenzeile ist ungueltig.');
            }

            if (!array_key_exists('days', $rowRaw) || !is_array($rowRaw['days'])) {
                throw new InvalidWorkspaceArchiveException('Feld "days" in Wochenzeile fehlt oder ist ungueltig.');
            }

            $rows[] = new EmployeeWeekRecord(
                staffId: StaffId::fromString($this->requireString($rowRaw, 'staff_id')),
                days: $this->daysFromArray($rowRaw['days']),
                weeklyWorkDaysOverride: $this->optionalInt($rowRaw, 'weekly_work_days_override'),
                extraRowVisible: $this->requireBool($rowRaw, 'extra_row_visible'),
            );
        }

        $hasPublicationFields = array_key_exists('published_at', $weekRaw) || array_key_exists('published_snapshot', $weekRaw);
        $publishedAt = null;
        $publishedByUserId = null;
        $publishedSnapshot = null;

        if ($hasPublicationFields) {
            $publishedAtRaw = $this->optionalString($weekRaw, 'published_at');
            if ($publishedAtRaw !== null) {
                try {
                    $publishedAt = (new \DateTimeImmutable($publishedAtRaw))->setTimezone(new \DateTimeZone('UTC'));
                } catch (\Exception $exception) {
                    throw new InvalidWorkspaceArchiveException(sprintf('Ungueltiger Zeitstempel published_at in KW %d.', $weekNumber), 0, $exception);
                }
            }

            $publishedByUserId = $this->optionalString($weekRaw, 'published_by_user_id');
            if (array_key_exists('published_snapshot', $weekRaw) && $weekRaw['published_snapshot'] !== null) {
                if (!is_array($weekRaw['published_snapshot'])) {
                    throw new InvalidWorkspaceArchiveException(sprintf('Feld "published_snapshot" in KW %d muss ein Objekt oder null sein.', $weekNumber));
                }
                $publishedSnapshot = $this->publishedSnapshotFromArray($weekRaw['published_snapshot']);
            }
        } elseif ($notices !== [] || $rows !== []) {
            // Backward compatibility: legacy .zip archives created before Milestone 14A contain live schedules without publication metadata
            $publishedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
            $publishedSnapshot = new PublishedWeekSnapshot(
                facilityDayNotices: $notices,
                employeeRows: $rows,
            );
        }

        return new WeekScheduleRecord(
            weekNumber: $weekNumber,
            facilityDayNotices: $notices,
            employeeRows: $rows,
            publishedAt: $publishedAt,
            publishedByUserId: $publishedByUserId,
            publishedSnapshot: $publishedSnapshot,
        );
    }

    /**
     * @return array<string, int>
     */
    private function blockToArray(ShiftBlockRecord $block): array
    {
        return [
            'start_hour' => $block->startHour,
            'start_minute' => $block->startMinute,
            'end_hour' => $block->endHour,
            'end_minute' => $block->endMinute,
        ];
    }

    /**
     * @param array<mixed, mixed> $data
     */
    private function optionalBlock(array $data, string $key): ?ShiftBlockRecord
    {
        if (!array_key_exists($key, $data) || $data[$key] === null) {
            return null;
        }

        if (!is_array($data[$key])) {
            throw new InvalidWorkspaceArchiveException(sprintf('Feld "%s" muss ein Dienstblock-Objekt oder null sein.', $key));
        }

        return new ShiftBlockRecord(
            startHour: $this->requireInt($data[$key], 'start_hour'),
            startMinute: $this->requireInt($data[$key], 'start_minute'),
            endHour: $this->requireInt($data[$key], 'end_hour'),
            endMinute: $this->requireInt($data[$key], 'end_minute'),
        );
    }

    /**
     * @param array<mixed, mixed> $data
     *
     * @return list<ShiftBlockRecord>
     */
    private function optionalBlockList(array $data, string $key): array
    {
        $blocks = [];
        foreach ($this->optionalList($data, $key) as $index => $blockRaw) {
            if (!is_array($blockRaw)) {
                throw new InvalidWorkspaceArchiveException(sprintf('Dienstblock #%d in "%s" ist ungueltig.', $index, $key));
            }
            $blocks[] = new ShiftBlockRecord(
                startHour: $this->requireInt($blockRaw, 'start_hour'),
                startMinute: $this->requireInt($blockRaw, 'start_minute'),
                endHour: $this->requireInt($blockRaw, 'end_hour'),
                endMinute: $this->requireInt($blockRaw, 'end_minute'),
            );
        }

        return $blocks;
    }

    /**
     * @param array<mixed, mixed> $data
     */
    private function requireString(array $data, string $key): string
    {
        if (!array_key_exists($key, $data) || !is_string($data[$key])) {
            throw new InvalidWorkspaceArchiveException(sprintf('Feld "%s" fehlt oder ist kein Text.', $key));
        }

        return $data[$key];
    }

    /**
     * @param array<mixed, mixed> $data
     */
    private function optionalString(array $data, string $key): ?string
    {
        if (!array_key_exists($key, $data) || $data[$key] === null) {
            return null;
        }

        if (!is_string($data[$key])) {
            throw new InvalidWorkspaceArchiveException(sprintf('Feld "%s" muss Text oder null sein.', $key));
        }

        return $data[$key];
    }

    /**
     * @param array<mixed, mixed> $data
     */
    private function requireInt(array $data, string $key): int
    {
        if (!array_key_exists($key, $data) || !is_int($data[$key])) {
            throw new InvalidWorkspaceArchiveException(sprintf('Feld "%s" fehlt oder ist keine Ganzzahl.', $key));
        }

        return $data[$key];
    }

    /**
     * @param array<mixed, mixed> $data
     */
    private function optionalInt(array $data, string $key): ?int
    {
        if (!array_key_exists($key, $data) || $data[$key] === null) {
            return null;
        }

        if (!is_int($data[$key])) {
            throw new InvalidWorkspaceArchiveException(sprintf('Feld "%s" muss eine Ganzzahl oder null sein.', $key));
        }

        return $data[$key];
    }

    /**
     * @param array<mixed, mixed> $data
     */
    private function requireFloat(array $data, string $key): float
    {
        if (!array_key_exists($key, $data) || (!is_int($data[$key]) && !is_float($data[$key]))) {
            throw new InvalidWorkspaceArchiveException(sprintf('Feld "%s" fehlt oder ist keine Zahl.', $key));
        }

        return (float) $data[$key];
    }

    /**
     * @param array<mixed, mixed> $data
     */
    private function optionalFloat(array $data, string $key): ?float
    {
        if (!array_key_exists($key, $data) || $data[$key] === null) {
            return null;
        }

        if (!is_int($data[$key]) && !is_float($data[$key])) {
            throw new InvalidWorkspaceArchiveException(sprintf('Feld "%s" muss eine Zahl oder null sein.', $key));
        }

        return (float) $data[$key];
    }

    /**
     * @param array<mixed, mixed> $data
     */
    private function requireBool(array $data, string $key): bool
    {
        if (!array_key_exists($key, $data) || !is_bool($data[$key])) {
            throw new InvalidWorkspaceArchiveException(sprintf('Feld "%s" fehlt oder ist kein Wahrheitswert.', $key));
        }

        return $data[$key];
    }

    /**
     * @param array<mixed, mixed> $data
     *
     * @return list<mixed>
     */
    private function requireList(array $data, string $key): array
    {
        if (!array_key_exists($key, $data) || !is_array($data[$key]) || !array_is_list($data[$key])) {
            throw new InvalidWorkspaceArchiveException(sprintf('Feld "%s" fehlt oder ist keine Liste.', $key));
        }

        return $data[$key];
    }

    /**
     * @param array<mixed, mixed> $data
     *
     * @return list<mixed>
     */
    private function optionalList(array $data, string $key): array
    {
        if (!array_key_exists($key, $data) || $data[$key] === null) {
            return [];
        }

        return $this->requireList($data, $key);
    }

    /**
     * @param array<mixed, mixed> $data
     *
     * @return list<int>
     */
    private function requireIntList(array $data, string $key): array
    {
        $items = $this->requireList($data, $key);
        $ints = [];
        foreach ($items as $item) {
            if (!is_int($item)) {
                throw new InvalidWorkspaceArchiveException(sprintf('Feld "%s" darf nur Ganzzahlen enthalten.', $key));
            }
            $ints[] = $item;
        }

        return $ints;
    }

    /**
     * @param array<mixed, mixed> $data
     *
     * @return list<int>
     */
    private function optionalIntList(array $data, string $key): array
    {
        if (!array_key_exists($key, $data) || $data[$key] === null) {
            return [];
        }

        return $this->requireIntList($data, $key);
    }

    /**
     * @param array<mixed, mixed> $data
     *
     * @return list<string>
     */
    private function optionalStringList(array $data, string $key): array
    {
        if (!array_key_exists($key, $data) || $data[$key] === null) {
            return [];
        }

        $items = $this->requireList($data, $key);
        $strings = [];
        foreach ($items as $item) {
            if (!is_string($item)) {
                throw new InvalidWorkspaceArchiveException(sprintf('Feld "%s" darf nur Texte enthalten.', $key));
            }
            $strings[] = $item;
        }

        return $strings;
    }

    /**
     * @param array<mixed, mixed> $data
     */
    private function optionalRollingRulePeriod(array $data, string $key): ?RollingRulePeriod
    {
        if (!array_key_exists($key, $data) || $data[$key] === null) {
            return null;
        }

        if (!is_array($data[$key])) {
            throw new InvalidWorkspaceArchiveException(sprintf('Feld "%s" muss ein Zeitraum-Objekt oder null sein.', $key));
        }

        return RollingRulePeriod::fromArray($data[$key]);
    }

    /**
     * @param array<mixed, mixed> $data
     */
    private function optionalBool(array $data, string $key, bool $default): bool
    {
        if (!array_key_exists($key, $data) || $data[$key] === null) {
            return $default;
        }

        if (!is_bool($data[$key])) {
            throw new InvalidWorkspaceArchiveException(sprintf('Feld "%s" muss ein Wahrheitswert sein.', $key));
        }

        return $data[$key];
    }

    /**
     * @param array<int, int> $map
     *
     * @return array<int, int>
     */
    private function weekdayIntMapToArray(array $map): array
    {
        $serialized = [];
        foreach ($map as $day => $value) {
            $serialized[$day] = $value;
        }
        ksort($serialized);

        return $serialized;
    }

    /**
     * @param array<mixed, mixed> $data
     *
     * @return array<int, int>
     */
    private function optionalWeekdayIntMap(array $data, string $key): array
    {
        if (!array_key_exists($key, $data) || $data[$key] === null) {
            return [];
        }

        if (!is_array($data[$key])) {
            throw new InvalidWorkspaceArchiveException(sprintf('Feld "%s" muss ein Objekt/Array mit Wochentagen sein.', $key));
        }

        $result = [];
        foreach ($data[$key] as $dayKey => $value) {
            if ((!is_int($dayKey) && !ctype_digit($dayKey)) || !is_int($value)) {
                throw new InvalidWorkspaceArchiveException(sprintf('Ungueltiger Eintrag in "%s".', $key));
            }
            $result[(int) $dayKey] = $value;
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private function overtimeCreditToArray(OvertimeCreditRecord $credit): array
    {
        return [
            'id' => $credit->id,
            'facility_id' => $credit->facilityId,
            'staff_id' => $credit->staffId,
            'credit_date' => $credit->creditDate,
            'minutes' => $credit->minutes,
            'reason_preset' => $credit->reasonPreset,
            'reason' => $credit->reason,
            'granted_by_user_id' => $credit->grantedByUserId,
            'granted_by_name' => $credit->grantedByName,
            'granted_at' => $credit->grantedAt->format(\DateTimeInterface::ATOM),
            'revoked_at' => $credit->revokedAt?->format(\DateTimeInterface::ATOM),
            'revoked_by_user_id' => $credit->revokedByUserId,
            'revoked_by_name' => $credit->revokedByName,
            'revocation_reason' => $credit->revocationReason,
        ];
    }

    /**
     * @param list<mixed> $creditsRaw
     *
     * @return list<OvertimeCreditRecord>
     */
    private function overtimeCreditsFromList(array $creditsRaw, string $fallbackFacilityId): array
    {
        $credits = [];
        $utc = new \DateTimeZone('UTC');

        foreach ($creditsRaw as $index => $raw) {
            if (!is_array($raw)) {
                throw new InvalidWorkspaceArchiveException(sprintf('Mehrzeit-Gutschrift #%d ist ungueltig.', $index));
            }

            $grantedAtRaw = $this->requireString($raw, 'granted_at');
            try {
                $grantedAt = (new \DateTimeImmutable($grantedAtRaw))->setTimezone($utc);
            } catch (\Exception $exception) {
                throw new InvalidWorkspaceArchiveException(sprintf('Ungueltiger Zeitstempel granted_at in Mehrzeit-Gutschrift #%d.', $index), 0, $exception);
            }

            $revokedAtRaw = $this->optionalString($raw, 'revoked_at');
            $revokedAt = null;
            if ($revokedAtRaw !== null) {
                try {
                    $revokedAt = (new \DateTimeImmutable($revokedAtRaw))->setTimezone($utc);
                } catch (\Exception $exception) {
                    throw new InvalidWorkspaceArchiveException(sprintf('Ungueltiger Zeitstempel revoked_at in Mehrzeit-Gutschrift #%d.', $index), 0, $exception);
                }
            }

            $credits[] = new OvertimeCreditRecord(
                id: $this->requireString($raw, 'id'),
                facilityId: $this->optionalString($raw, 'facility_id') ?? $fallbackFacilityId,
                staffId: $this->requireString($raw, 'staff_id'),
                creditDate: $this->requireString($raw, 'credit_date'),
                minutes: $this->requireInt($raw, 'minutes'),
                reasonPreset: $this->requireString($raw, 'reason_preset'),
                reason: $this->requireString($raw, 'reason'),
                grantedByUserId: $this->requireString($raw, 'granted_by_user_id'),
                grantedByName: $this->requireString($raw, 'granted_by_name'),
                grantedAt: $grantedAt,
                revokedAt: $revokedAt,
                revokedByUserId: $this->optionalString($raw, 'revoked_by_user_id'),
                revokedByName: $this->optionalString($raw, 'revoked_by_name'),
                revocationReason: $this->optionalString($raw, 'revocation_reason'),
            );
        }

        return $credits;
    }
}
