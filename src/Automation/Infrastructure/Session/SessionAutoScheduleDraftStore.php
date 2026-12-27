<?php

declare(strict_types=1);

namespace App\Automation\Infrastructure\Session;

use App\Automation\Application\AutoSchedule\AutoScheduleDraftStoreInterface;
use App\Automation\Application\AutoSchedule\StoredAutoScheduleDraft;
use App\Automation\Domain\ApplyConflictMode;
use App\Automation\Domain\AutoSchedule\AutoScheduleDiagnostics;
use App\Contracts\Automation\AutoPlanningMode;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\DayEventRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

final readonly class SessionAutoScheduleDraftStore implements AutoScheduleDraftStoreInterface
{
    private const string SESSION_PREFIX = 'dpz_auto_draft.';
    private const string LATEST_PREFIX = 'dpz_auto_draft_latest.';

    public function __construct(
        private RequestStack $requestStack,
    ) {
    }

    public function save(StoredAutoScheduleDraft $draft): void
    {
        $session = $this->requireSession();
        $key = $this->draftKey($draft->facilityId, $draft->planningYear, $draft->draftId);

        $session->set($key, $this->serializeDraft($draft));
        $session->set($this->latestKey($draft->facilityId, $draft->planningYear), $draft->draftId);
    }

    public function load(FacilityId $facilityId, int $planningYear, string $draftId): ?StoredAutoScheduleDraft
    {
        $session = $this->findSession();
        if ($session === null) {
            return null;
        }

        $raw = $session->get($this->draftKey($facilityId, $planningYear, $draftId));
        if (!is_array($raw)) {
            return null;
        }

        return $this->deserializeDraft($raw);
    }

    public function loadLatest(FacilityId $facilityId, int $planningYear): ?StoredAutoScheduleDraft
    {
        $session = $this->findSession();
        if ($session === null) {
            return null;
        }

        $latestDraftId = $session->get($this->latestKey($facilityId, $planningYear));
        if (!is_string($latestDraftId) || $latestDraftId === '') {
            return null;
        }

        return $this->load($facilityId, $planningYear, $latestDraftId);
    }

    public function delete(FacilityId $facilityId, int $planningYear, string $draftId): void
    {
        $session = $this->findSession();
        if ($session === null) {
            return;
        }

        $session->remove($this->draftKey($facilityId, $planningYear, $draftId));
        $latestKey = $this->latestKey($facilityId, $planningYear);
        if ($session->get($latestKey) === $draftId) {
            $session->remove($latestKey);
        }
    }

    private function draftKey(FacilityId $facilityId, int $planningYear, string $draftId): string
    {
        return self::SESSION_PREFIX.$facilityId->toString().'.'.$planningYear.'.'.$draftId;
    }

    private function latestKey(FacilityId $facilityId, int $planningYear): string
    {
        return self::LATEST_PREFIX.$facilityId->toString().'.'.$planningYear;
    }

    private function findSession(): ?SessionInterface
    {
        $request = $this->requestStack->getCurrentRequest();
        if ($request === null || !$request->hasSession()) {
            return null;
        }

        return $request->getSession();
    }

    private function requireSession(): SessionInterface
    {
        $session = $this->findSession();
        if ($session === null) {
            throw new \RuntimeException('Keine aktive HTTP-Sitzung fuer Auto-Planer-Entwuerfe verfuegbar.');
        }

        return $session;
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeDraft(StoredAutoScheduleDraft $draft): array
    {
        $serializedWeeks = [];
        foreach ($draft->weeks as $week) {
            $notices = [];
            foreach ($week->facilityDayNotices as $day => $notice) {
                $notices[(string) $day] = $notice;
            }

            $rows = [];
            foreach ($week->employeeRows as $row) {
                $days = [];
                foreach ($row->days as $dayNum => $day) {
                    $days[(string) $dayNum] = [
                        'day_of_week' => $day->dayOfWeek,
                        'block1' => $day->block1 !== null ? [
                            'start_hour' => $day->block1->startHour,
                            'start_minute' => $day->block1->startMinute,
                            'end_hour' => $day->block1->endHour,
                            'end_minute' => $day->block1->endMinute,
                        ] : null,
                        'block2' => $day->block2 !== null ? [
                            'start_hour' => $day->block2->startHour,
                            'start_minute' => $day->block2->startMinute,
                            'end_hour' => $day->block2->endHour,
                            'end_minute' => $day->block2->endMinute,
                        ] : null,
                        'additional_blocks' => array_map(
                            static fn (ShiftBlockRecord $block): array => [
                                'start_hour' => $block->startHour,
                                'start_minute' => $block->startMinute,
                                'end_hour' => $block->endHour,
                                'end_minute' => $block->endMinute,
                            ],
                            $day->additionalBlocks,
                        ),
                        'day_note' => $day->dayNote,
                        'manual_break_correction_minutes' => $day->manualBreakCorrectionMinutes,
                        'manual_overtime_correction_decimal' => $day->manualOvertimeCorrectionDecimal,
                        'manual_overtime_correction_minutes' => $day->manualOvertimeCorrectionMinutes,
                        'weekly_hours_override' => $day->weeklyHoursOverride,
                        'timesheet_remark_override' => $day->timesheetRemarkOverride,
                        'employee_timesheet_note' => $day->employeeTimesheetNote,
                        'actual_block1' => $day->actualBlock1 !== null ? [
                            'start_hour' => $day->actualBlock1->startHour,
                            'start_minute' => $day->actualBlock1->startMinute,
                            'end_hour' => $day->actualBlock1->endHour,
                            'end_minute' => $day->actualBlock1->endMinute,
                        ] : null,
                        'actual_block2' => $day->actualBlock2 !== null ? [
                            'start_hour' => $day->actualBlock2->startHour,
                            'start_minute' => $day->actualBlock2->startMinute,
                            'end_hour' => $day->actualBlock2->endHour,
                            'end_minute' => $day->actualBlock2->endMinute,
                        ] : null,
                        'actual_additional_blocks' => array_map(
                            static fn (ShiftBlockRecord $block): array => [
                                'start_hour' => $block->startHour,
                                'start_minute' => $block->startMinute,
                                'end_hour' => $block->endHour,
                                'end_minute' => $block->endMinute,
                            ],
                            $day->actualAdditionalBlocks,
                        ),
                        'actual_break_correction_minutes' => $day->actualBreakCorrectionMinutes,
                        'actual_correction_reason' => $day->actualCorrectionReason,
                        'actual_recorded_by_display_name' => $day->actualRecordedByDisplayName,
                        'auto_generated' => $day->autoGenerated,
                        'is_flextime_day' => $day->isFlextimeDay,
                        'flextime_label' => $day->flextimeLabel,
                        'day_events' => array_map(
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
                        ),
                    ];
                }

                $rows[] = [
                    'staff_id' => $row->staffId->toString(),
                    'weekly_work_days_override' => $row->weeklyWorkDaysOverride,
                    'extra_row_visible' => $row->extraRowVisible,
                    'days' => $days,
                ];
            }

            $serializedWeeks[] = [
                'week_number' => $week->weekNumber,
                'facility_day_notices' => $notices,
                'employee_rows' => $rows,
            ];
        }

        return [
            'draft_id' => $draft->draftId,
            'facility_id' => $draft->facilityId->toString(),
            'planning_year' => $draft->planningYear,
            'from_week' => $draft->fromWeek,
            'to_week' => $draft->toWeek,
            'conflict_mode' => $draft->conflictMode->value,
            'weeks' => $serializedWeeks,
            'week_notes' => $draft->weekNotesByNumber,
            'week_stats' => $draft->weekStatsByNumber,
            'diagnostics' => $draft->diagnostics->toArray(),
            'created_at' => $draft->createdAtIso,
            'variation_seed' => $draft->variationSeed,
            'include_weekend' => $draft->includeWeekend,
            'planning_mode' => $draft->planningMode->value,
        ];
    }

    /**
     * @param array<mixed, mixed> $data
     */
    private function deserializeDraft(array $data): ?StoredAutoScheduleDraft
    {
        if (
            !is_string($data['draft_id'] ?? null)
            || !is_string($data['facility_id'] ?? null)
            || !is_int($data['planning_year'] ?? null)
            || !is_int($data['from_week'] ?? null)
            || !is_int($data['to_week'] ?? null)
            || !is_string($data['conflict_mode'] ?? null)
            || !is_array($data['weeks'] ?? null)
        ) {
            return null;
        }

        $conflictMode = ApplyConflictMode::tryFrom($data['conflict_mode']);
        if ($conflictMode === null) {
            return null;
        }

        $weeks = [];
        foreach ($data['weeks'] as $weekRaw) {
            if (!is_array($weekRaw) || !is_int($weekRaw['week_number'] ?? null)) {
                return null;
            }

            $notices = [];
            if (is_array($weekRaw['facility_day_notices'] ?? null)) {
                foreach ($weekRaw['facility_day_notices'] as $dayKey => $notice) {
                    if (is_string($notice)) {
                        $notices[(int) $dayKey] = $notice;
                    }
                }
            }

            $rows = [];
            if (is_array($weekRaw['employee_rows'] ?? null)) {
                foreach ($weekRaw['employee_rows'] as $rowRaw) {
                    if (!is_array($rowRaw) || !is_string($rowRaw['staff_id'] ?? null) || !is_array($rowRaw['days'] ?? null)) {
                        continue;
                    }

                    $days = [];
                    foreach ($rowRaw['days'] as $dayRaw) {
                        if (!is_array($dayRaw) || !is_int($dayRaw['day_of_week'] ?? null)) {
                            continue;
                        }
                        $dayEvents = [];
                        if (is_array($dayRaw['day_events'] ?? null)) {
                            foreach ($dayRaw['day_events'] as $eventRaw) {
                                if (!is_array($eventRaw) || !is_string($eventRaw['id'] ?? null) || !is_string($eventRaw['title'] ?? null)) {
                                    continue;
                                }
                                $targetAreaRaw = is_string($eventRaw['target_area_id'] ?? null) ? $eventRaw['target_area_id'] : null;
                                $dayEvents[] = new DayEventRecord(
                                    id: $eventRaw['id'],
                                    templateId: is_string($eventRaw['template_id'] ?? null) ? $eventRaw['template_id'] : null,
                                    code: is_string($eventRaw['code'] ?? null) ? $eventRaw['code'] : 'custom',
                                    title: $eventRaw['title'],
                                    startHour: is_int($eventRaw['start_hour'] ?? null) ? $eventRaw['start_hour'] : null,
                                    startMinute: is_int($eventRaw['start_minute'] ?? null) ? $eventRaw['start_minute'] : null,
                                    endHour: is_int($eventRaw['end_hour'] ?? null) ? $eventRaw['end_hour'] : null,
                                    endMinute: is_int($eventRaw['end_minute'] ?? null) ? $eventRaw['end_minute'] : null,
                                    countsInGroupCoverage: is_bool($eventRaw['counts_in_group_coverage'] ?? null) && $eventRaw['counts_in_group_coverage'],
                                    targetAreaId: $targetAreaRaw !== null ? AreaId::fromString($targetAreaRaw) : null,
                                    note: is_string($eventRaw['note'] ?? null) ? $eventRaw['note'] : null,
                                    privateNote: is_string($eventRaw['private_note'] ?? null) ? $eventRaw['private_note'] : null,
                                    enteredByEmployee: is_bool($eventRaw['entered_by_employee'] ?? null) && $eventRaw['entered_by_employee'],
                                    createdByDisplayName: is_string($eventRaw['created_by_display_name'] ?? null) ? $eventRaw['created_by_display_name'] : null,
                                );
                            }
                        }

                        $dayOfWeek = $dayRaw['day_of_week'];
                        $days[$dayOfWeek] = new DayEntryRecord(
                            dayOfWeek: $dayOfWeek,
                            block1: $this->deserializeBlock($dayRaw['block1'] ?? null),
                            block2: $this->deserializeBlock($dayRaw['block2'] ?? null),
                            dayNote: is_string($dayRaw['day_note'] ?? null) ? $dayRaw['day_note'] : null,
                            manualBreakCorrectionMinutes: is_int($dayRaw['manual_break_correction_minutes'] ?? null) ? $dayRaw['manual_break_correction_minutes'] : 0,
                            manualOvertimeCorrectionDecimal: (is_float($dayRaw['manual_overtime_correction_decimal'] ?? null) || is_int($dayRaw['manual_overtime_correction_decimal'] ?? null)) ? (float) $dayRaw['manual_overtime_correction_decimal'] : 0.0,
                            manualOvertimeCorrectionMinutes: is_int($dayRaw['manual_overtime_correction_minutes'] ?? null) ? $dayRaw['manual_overtime_correction_minutes'] : 0,
                            weeklyHoursOverride: (is_float($dayRaw['weekly_hours_override'] ?? null) || is_int($dayRaw['weekly_hours_override'] ?? null)) ? (float) $dayRaw['weekly_hours_override'] : null,
                            timesheetRemarkOverride: is_string($dayRaw['timesheet_remark_override'] ?? null) ? $dayRaw['timesheet_remark_override'] : null,
                            actualBlock1: $this->deserializeBlock($dayRaw['actual_block1'] ?? null),
                            actualBlock2: $this->deserializeBlock($dayRaw['actual_block2'] ?? null),
                            actualBreakCorrectionMinutes: is_int($dayRaw['actual_break_correction_minutes'] ?? null) ? $dayRaw['actual_break_correction_minutes'] : null,
                            actualCorrectionReason: is_string($dayRaw['actual_correction_reason'] ?? null) ? $dayRaw['actual_correction_reason'] : null,
                            actualRecordedByDisplayName: is_string($dayRaw['actual_recorded_by_display_name'] ?? null) ? $dayRaw['actual_recorded_by_display_name'] : null,
                            dayEvents: $dayEvents,
                            additionalBlocks: $this->deserializeBlockList($dayRaw['additional_blocks'] ?? null),
                            actualAdditionalBlocks: $this->deserializeBlockList($dayRaw['actual_additional_blocks'] ?? null),
                            employeeTimesheetNote: is_string($dayRaw['employee_timesheet_note'] ?? null) ? $dayRaw['employee_timesheet_note'] : null,
                            autoGenerated: is_bool($dayRaw['auto_generated'] ?? null) && $dayRaw['auto_generated'],
                            isFlextimeDay: is_bool($dayRaw['is_flextime_day'] ?? null) && $dayRaw['is_flextime_day'],
                            flextimeLabel: is_string($dayRaw['flextime_label'] ?? null) ? $dayRaw['flextime_label'] : '',
                        );
                    }

                    $rows[] = new EmployeeWeekRecord(
                        staffId: StaffId::fromString($rowRaw['staff_id']),
                        days: $days,
                        weeklyWorkDaysOverride: is_int($rowRaw['weekly_work_days_override'] ?? null) ? $rowRaw['weekly_work_days_override'] : null,
                        extraRowVisible: is_bool($rowRaw['extra_row_visible'] ?? null) && $rowRaw['extra_row_visible'],
                    );
                }
            }

            $weeks[] = new WeekScheduleRecord(
                weekNumber: $weekRaw['week_number'],
                facilityDayNotices: $notices,
                employeeRows: $rows,
            );
        }

        /** @var array<int, list<string>> $weekNotes */
        $weekNotes = [];
        if (is_array($data['week_notes'] ?? null)) {
            foreach ($data['week_notes'] as $weekNum => $notesRaw) {
                if (!is_array($notesRaw)) {
                    continue;
                }
                $notes = [];
                foreach ($notesRaw as $note) {
                    if (is_string($note)) {
                        $notes[] = $note;
                    }
                }
                $weekNotes[(int) $weekNum] = $notes;
            }
        }

        /** @var array<int, array{assignedShifts: int, preservedAbsences: int, preservedExistingShifts: int}> $weekStats */
        $weekStats = [];
        if (is_array($data['week_stats'] ?? null)) {
            foreach ($data['week_stats'] as $weekNum => $statsRaw) {
                if (!is_array($statsRaw)) {
                    continue;
                }
                $weekStats[(int) $weekNum] = [
                    'assignedShifts' => is_int($statsRaw['assignedShifts'] ?? null) ? $statsRaw['assignedShifts'] : 0,
                    'preservedAbsences' => is_int($statsRaw['preservedAbsences'] ?? null) ? $statsRaw['preservedAbsences'] : 0,
                    'preservedExistingShifts' => is_int($statsRaw['preservedExistingShifts'] ?? null) ? $statsRaw['preservedExistingShifts'] : 0,
                ];
            }
        }

        $diagnosticsRaw = is_array($data['diagnostics'] ?? null) ? $data['diagnostics'] : [];
        /** @var array<string, mixed> $diagnosticsData */
        $diagnosticsData = [];
        foreach ($diagnosticsRaw as $k => $v) {
            if (is_string($k)) {
                $diagnosticsData[$k] = $v;
            }
        }

        return new StoredAutoScheduleDraft(
            draftId: $data['draft_id'],
            facilityId: FacilityId::fromString($data['facility_id']),
            planningYear: $data['planning_year'],
            fromWeek: $data['from_week'],
            toWeek: $data['to_week'],
            conflictMode: $conflictMode,
            weeks: $weeks,
            weekNotesByNumber: $weekNotes,
            weekStatsByNumber: $weekStats,
            diagnostics: AutoScheduleDiagnostics::fromArray($diagnosticsData),
            createdAtIso: is_string($data['created_at'] ?? null) ? $data['created_at'] : '',
            variationSeed: is_int($data['variation_seed'] ?? null) ? max(0, $data['variation_seed']) : 0,
            includeWeekend: is_bool($data['include_weekend'] ?? null) && $data['include_weekend'],
            planningMode: is_string($data['planning_mode'] ?? null)
                ? (AutoPlanningMode::tryFrom($data['planning_mode']) ?? AutoPlanningMode::Rules)
                : AutoPlanningMode::Rules,
        );
    }

    private function deserializeBlock(mixed $raw): ?ShiftBlockRecord
    {
        if (
            !is_array($raw)
            || !is_int($raw['start_hour'] ?? null)
            || !is_int($raw['start_minute'] ?? null)
            || !is_int($raw['end_hour'] ?? null)
            || !is_int($raw['end_minute'] ?? null)
        ) {
            return null;
        }

        return new ShiftBlockRecord(
            startHour: $raw['start_hour'],
            startMinute: $raw['start_minute'],
            endHour: $raw['end_hour'],
            endMinute: $raw['end_minute'],
        );
    }

    /**
     * @return list<ShiftBlockRecord>
     */
    private function deserializeBlockList(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $blocks = [];
        foreach ($raw as $item) {
            $block = $this->deserializeBlock($item);
            if ($block !== null) {
                $blocks[] = $block;
            }
        }

        return $blocks;
    }
}
