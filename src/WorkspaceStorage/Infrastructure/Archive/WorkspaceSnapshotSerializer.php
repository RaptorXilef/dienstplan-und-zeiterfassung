<?php

declare(strict_types=1);

namespace App\WorkspaceStorage\Infrastructure\Archive;

use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityAreaSummary;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\InvalidWorkspaceArchiveException;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;

final readonly class WorkspaceSnapshotSerializer
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(WorkspaceSnapshot $snapshot): array
    {
        return [
            'schema_version' => $snapshot->schemaVersion,
            'facility_id' => $snapshot->facilityId->toString(),
            'planning_year' => $snapshot->planningYear,
            'facility_name' => $snapshot->facilityName,
            'facility_type' => $snapshot->facilityType->value,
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
                static fn (StaffMemberRecord $staff): array => [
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
                ],
                $snapshot->staffMembers,
            ),
            'weeks' => array_map(
                fn (WeekScheduleRecord $week): array => $this->weekToArray($week),
                $snapshot->weeks,
            ),
        ];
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
            $facilityType = FacilityType::tryFrom($facilityTypeRaw);
            if ($facilityType === null) {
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
            $staffMembers = [];
            foreach ($staffRaw as $index => $memberRaw) {
                if (!is_array($memberRaw)) {
                    throw new InvalidWorkspaceArchiveException(sprintf('Mitarbeitereintrag #%d ist ungueltig.', $index));
                }

                $areaIdRaw = $this->optionalString($memberRaw, 'area_id');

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
                );
            }

            $weeksRaw = $this->requireList($data, 'weeks');
            $weeks = [];
            foreach ($weeksRaw as $index => $weekRaw) {
                if (!is_array($weekRaw)) {
                    throw new InvalidWorkspaceArchiveException(sprintf('Wocheneintrag #%d ist ungueltig.', $index));
                }

                $weeks[] = $this->weekFromArray($weekRaw);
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
            );
        } catch (InvalidWorkspaceArchiveException $exception) {
            throw $exception;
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
            $serialized[$dayOfWeek] = [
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
            );
        }

        return $days;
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
            if ((!is_int($dayKey) && !ctype_digit((string) $dayKey)) || !is_string($notice)) {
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

        return new WeekScheduleRecord(
            weekNumber: $weekNumber,
            facilityDayNotices: $notices,
            employeeRows: $rows,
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
}
