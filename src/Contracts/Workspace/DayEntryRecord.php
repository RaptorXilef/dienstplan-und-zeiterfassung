<?php

declare(strict_types=1);

namespace App\Contracts\Workspace;

final readonly class DayEntryRecord
{
    public ?string $dayNote;
    public ?string $timesheetRemarkOverride;
    public ?string $actualCorrectionReason;
    public ?string $actualRecordedByDisplayName;
    public ?string $employeeTimesheetNote;

    /**
     * @var list<DayEventRecord>
     */
    public array $dayEvents;

    /**
     * @var list<ShiftBlockRecord>
     */
    public array $additionalBlocks;

    /**
     * @var list<ShiftBlockRecord>
     */
    public array $actualAdditionalBlocks;

    /**
     * @param list<DayEventRecord>   $dayEvents
     * @param list<ShiftBlockRecord> $additionalBlocks
     * @param list<ShiftBlockRecord> $actualAdditionalBlocks
     */
    public function __construct(
        public int $dayOfWeek,
        public ?ShiftBlockRecord $block1 = null,
        public ?ShiftBlockRecord $block2 = null,
        ?string $dayNote = null,
        public int $manualBreakCorrectionMinutes = 0,
        public float $manualOvertimeCorrectionDecimal = 0.0,
        public int $manualOvertimeCorrectionMinutes = 0,
        public ?float $weeklyHoursOverride = null,
        ?string $timesheetRemarkOverride = null,
        public ?ShiftBlockRecord $actualBlock1 = null,
        public ?ShiftBlockRecord $actualBlock2 = null,
        public ?int $actualBreakCorrectionMinutes = null,
        ?string $actualCorrectionReason = null,
        ?string $actualRecordedByDisplayName = null,
        array $dayEvents = [],
        array $additionalBlocks = [],
        array $actualAdditionalBlocks = [],
        ?string $employeeTimesheetNote = null,
    ) {
        if ($dayOfWeek < 1 || $dayOfWeek > 5) {
            throw new \InvalidArgumentException(sprintf('Day of week must be between 1 and 5, got %d.', $dayOfWeek));
        }

        if (!is_finite($manualOvertimeCorrectionDecimal) || $manualOvertimeCorrectionDecimal < -100.0 || $manualOvertimeCorrectionDecimal > 100.0) {
            throw new \InvalidArgumentException(sprintf('Manual overtime correction decimal must be between -100 and 100, got %s.', (string) $manualOvertimeCorrectionDecimal));
        }

        if ($weeklyHoursOverride !== null && (!is_finite($weeklyHoursOverride) || $weeklyHoursOverride < 0.0 || $weeklyHoursOverride > 60.0)) {
            throw new \InvalidArgumentException(sprintf('Weekly hours override must be between 0 and 60, got %s.', (string) $weeklyHoursOverride));
        }

        if ($actualBreakCorrectionMinutes !== null && ($actualBreakCorrectionMinutes < -480 || $actualBreakCorrectionMinutes > 480)) {
            throw new \InvalidArgumentException(sprintf('Actual break correction minutes must be between -480 and 480, got %d.', $actualBreakCorrectionMinutes));
        }

        $trimmedNote = $dayNote !== null ? trim($dayNote) : null;
        $this->dayNote = $trimmedNote === '' ? null : $trimmedNote;

        $trimmedOverride = $timesheetRemarkOverride !== null ? trim($timesheetRemarkOverride) : null;
        $this->timesheetRemarkOverride = $trimmedOverride === '' ? null : $trimmedOverride;

        $trimmedActualReason = $actualCorrectionReason !== null ? trim($actualCorrectionReason) : null;
        $this->actualCorrectionReason = $trimmedActualReason === '' ? null : $trimmedActualReason;

        $trimmedRecordedBy = $actualRecordedByDisplayName !== null ? trim($actualRecordedByDisplayName) : null;
        $this->actualRecordedByDisplayName = $trimmedRecordedBy === '' ? null : $trimmedRecordedBy;

        $trimmedEmployeeNote = $employeeTimesheetNote !== null ? trim($employeeTimesheetNote) : null;
        $this->employeeTimesheetNote = $trimmedEmployeeNote === '' ? null : $trimmedEmployeeNote;

        $this->dayEvents = $dayEvents;
        $this->additionalBlocks = $additionalBlocks;
        $this->actualAdditionalBlocks = $actualAdditionalBlocks;
    }

    public function hasActualCorrection(): bool
    {
        return $this->actualBlock1 !== null;
    }

    /**
     * @return list<ShiftBlockRecord>
     */
    public function allPlannedBlocks(): array
    {
        $blocks = [];
        if ($this->block1 !== null) {
            $blocks[] = $this->block1;
        }
        if ($this->block2 !== null) {
            $blocks[] = $this->block2;
        }
        foreach ($this->additionalBlocks as $extraBlock) {
            $blocks[] = $extraBlock;
        }

        return $blocks;
    }

    /**
     * @return list<ShiftBlockRecord>
     */
    public function allActualBlocks(): array
    {
        $blocks = [];
        if ($this->actualBlock1 !== null) {
            $blocks[] = $this->actualBlock1;
        }
        if ($this->actualBlock2 !== null) {
            $blocks[] = $this->actualBlock2;
        }
        foreach ($this->actualAdditionalBlocks as $extraBlock) {
            $blocks[] = $extraBlock;
        }

        return $blocks;
    }

    /**
     * @param list<DayEventRecord> $dayEvents
     */
    public function withDayEvents(array $dayEvents): self
    {
        return new self(
            dayOfWeek: $this->dayOfWeek,
            block1: $this->block1,
            block2: $this->block2,
            dayNote: $this->dayNote,
            manualBreakCorrectionMinutes: $this->manualBreakCorrectionMinutes,
            manualOvertimeCorrectionDecimal: $this->manualOvertimeCorrectionDecimal,
            manualOvertimeCorrectionMinutes: $this->manualOvertimeCorrectionMinutes,
            weeklyHoursOverride: $this->weeklyHoursOverride,
            timesheetRemarkOverride: $this->timesheetRemarkOverride,
            actualBlock1: $this->actualBlock1,
            actualBlock2: $this->actualBlock2,
            actualBreakCorrectionMinutes: $this->actualBreakCorrectionMinutes,
            actualCorrectionReason: $this->actualCorrectionReason,
            actualRecordedByDisplayName: $this->actualRecordedByDisplayName,
            dayEvents: $dayEvents,
            additionalBlocks: $this->additionalBlocks,
            actualAdditionalBlocks: $this->actualAdditionalBlocks,
            employeeTimesheetNote: $this->employeeTimesheetNote,
        );
    }

    public function withEmployeeTimesheetNote(?string $employeeTimesheetNote): self
    {
        return new self(
            dayOfWeek: $this->dayOfWeek,
            block1: $this->block1,
            block2: $this->block2,
            dayNote: $this->dayNote,
            manualBreakCorrectionMinutes: $this->manualBreakCorrectionMinutes,
            manualOvertimeCorrectionDecimal: $this->manualOvertimeCorrectionDecimal,
            manualOvertimeCorrectionMinutes: $this->manualOvertimeCorrectionMinutes,
            weeklyHoursOverride: $this->weeklyHoursOverride,
            timesheetRemarkOverride: $this->timesheetRemarkOverride,
            actualBlock1: $this->actualBlock1,
            actualBlock2: $this->actualBlock2,
            actualBreakCorrectionMinutes: $this->actualBreakCorrectionMinutes,
            actualCorrectionReason: $this->actualCorrectionReason,
            actualRecordedByDisplayName: $this->actualRecordedByDisplayName,
            dayEvents: $this->dayEvents,
            additionalBlocks: $this->additionalBlocks,
            actualAdditionalBlocks: $this->actualAdditionalBlocks,
            employeeTimesheetNote: $employeeTimesheetNote,
        );
    }
}
