<?php

declare(strict_types=1);

namespace App\Contracts\Workspace;

use App\SharedKernel\Domain\StaffId;

final readonly class EmployeeSchedulingProfileRecord
{
    public const int DEFAULT_EARLIEST_START_HOUR = 6;
    public const int DEFAULT_EARLIEST_START_MINUTE = 15;
    public const int DEFAULT_LATEST_END_HOUR = 17;
    public const int DEFAULT_LATEST_END_MINUTE = 30;

    /**
     * @var list<int>
     */
    public array $allowedWeekdays;

    /**
     * @var list<EmployeeShiftAllowanceRecord>
     */
    public array $shiftAllowances;

    /**
     * @var list<string>
     */
    public array $assignedRuleTemplateIds;

    /**
     * @param list<int>                          $allowedWeekdays
     * @param list<EmployeeShiftAllowanceRecord> $shiftAllowances
     * @param list<string>                       $assignedRuleTemplateIds
     */
    public function __construct(
        public StaffId $staffId,
        public bool $autoScheduleEnabled = true,
        array $allowedWeekdays = [1, 2, 3, 4, 5],
        public int $earliestStartHour = self::DEFAULT_EARLIEST_START_HOUR,
        public int $earliestStartMinute = self::DEFAULT_EARLIEST_START_MINUTE,
        public int $latestEndHour = self::DEFAULT_LATEST_END_HOUR,
        public int $latestEndMinute = self::DEFAULT_LATEST_END_MINUTE,
        public ?int $preferredStartHour = null,
        public ?int $preferredStartMinute = null,
        public bool $allowSecondaryAreas = true,
        array $shiftAllowances = [],
        array $assignedRuleTemplateIds = [],
    ) {
        self::assertValidTime($this->earliestStartHour, $this->earliestStartMinute, 'Fruehester Beginn');
        self::assertValidTime($this->latestEndHour, $this->latestEndMinute, 'Spaetestes Ende');

        if ($this->latestEndMinutes() <= $this->earliestStartMinutes()) {
            throw new \InvalidArgumentException('Spaetestes Arbeitsende muss nach dem fruehesten Arbeitsbeginn liegen.');
        }

        if (($this->preferredStartHour === null) !== ($this->preferredStartMinute === null)) {
            throw new \InvalidArgumentException('Bevorzugte Startzeit muss mit Stunde und Minute angegeben werden.');
        }

        if ($this->preferredStartHour !== null && $this->preferredStartMinute !== null) {
            self::assertValidTime($this->preferredStartHour, $this->preferredStartMinute, 'Bevorzugter Beginn');
        }

        $normalizedWeekdays = [];
        foreach ($allowedWeekdays as $day) {
            if ($day < 1 || $day > 5) {
                throw new \InvalidArgumentException(sprintf('Wochentag "%d" muss zwischen 1 (Mo) und 5 (Fr) liegen.', $day));
            }
            $normalizedWeekdays[$day] = $day;
        }
        ksort($normalizedWeekdays);

        if ($this->autoScheduleEnabled && $normalizedWeekdays === []) {
            throw new \InvalidArgumentException('Mindestens ein erlaubter Wochentag muss fuer aktive Planungsprofile ausgewaehlt sein.');
        }

        $dedupedAllowances = [];
        foreach ($shiftAllowances as $allowance) {
            $dedupedAllowances[$allowance->shiftTypeId] = $allowance;
        }

        $dedupedTemplateIds = [];
        foreach ($assignedRuleTemplateIds as $templateId) {
            $trimmed = trim($templateId);
            if ($trimmed !== '') {
                $dedupedTemplateIds[$trimmed] = $trimmed;
            }
        }

        $this->allowedWeekdays = array_values($normalizedWeekdays);
        $this->shiftAllowances = array_values($dedupedAllowances);
        $this->assignedRuleTemplateIds = array_values($dedupedTemplateIds);
    }

    public static function defaultFor(
        StaffMemberRecord $staff,
        int $earliestStartHour = self::DEFAULT_EARLIEST_START_HOUR,
        int $earliestStartMinute = self::DEFAULT_EARLIEST_START_MINUTE,
        int $latestEndHour = self::DEFAULT_LATEST_END_HOUR,
        int $latestEndMinute = self::DEFAULT_LATEST_END_MINUTE,
    ): self {
        return new self(
            staffId: $staff->id,
            autoScheduleEnabled: true,
            allowedWeekdays: [1, 2, 3, 4, 5],
            earliestStartHour: $earliestStartHour,
            earliestStartMinute: $earliestStartMinute,
            latestEndHour: $latestEndHour,
            latestEndMinute: $latestEndMinute,
            preferredStartHour: null,
            preferredStartMinute: null,
            allowSecondaryAreas: $staff->secondaryAreaIds !== [],
            shiftAllowances: [],
        );
    }

    public function earliestStartMinutes(): int
    {
        return ($this->earliestStartHour * 60) + $this->earliestStartMinute;
    }

    public function latestEndMinutes(): int
    {
        return ($this->latestEndHour * 60) + $this->latestEndMinute;
    }

    public function preferredStartMinutes(): ?int
    {
        if ($this->preferredStartHour === null || $this->preferredStartMinute === null) {
            return null;
        }

        return ($this->preferredStartHour * 60) + $this->preferredStartMinute;
    }

    public function earliestStartFormatted(): string
    {
        return sprintf('%02d:%02d', $this->earliestStartHour, $this->earliestStartMinute);
    }

    public function latestEndFormatted(): string
    {
        return sprintf('%02d:%02d', $this->latestEndHour, $this->latestEndMinute);
    }

    public function preferredStartFormatted(): ?string
    {
        if ($this->preferredStartHour === null || $this->preferredStartMinute === null) {
            return null;
        }

        return sprintf('%02d:%02d', $this->preferredStartHour, $this->preferredStartMinute);
    }

    public function allowsWeekday(int $dayOfWeek): bool
    {
        return in_array($dayOfWeek, $this->allowedWeekdays, true);
    }

    public function findShiftAllowance(string $shiftTypeId): ?EmployeeShiftAllowanceRecord
    {
        foreach ($this->shiftAllowances as $allowance) {
            if ($allowance->shiftTypeId === $shiftTypeId) {
                return $allowance;
            }
        }

        return null;
    }

    /**
     * @param list<string> $templateIds
     */
    public function withAssignedRuleTemplateIds(array $templateIds): self
    {
        return new self(
            staffId: $this->staffId,
            autoScheduleEnabled: $this->autoScheduleEnabled,
            allowedWeekdays: $this->allowedWeekdays,
            earliestStartHour: $this->earliestStartHour,
            earliestStartMinute: $this->earliestStartMinute,
            latestEndHour: $this->latestEndHour,
            latestEndMinute: $this->latestEndMinute,
            preferredStartHour: $this->preferredStartHour,
            preferredStartMinute: $this->preferredStartMinute,
            allowSecondaryAreas: $this->allowSecondaryAreas,
            shiftAllowances: $this->shiftAllowances,
            assignedRuleTemplateIds: $templateIds,
        );
    }

    private static function assertValidTime(int $hour, int $minute, string $label): void
    {
        if ($hour < 0 || $hour > 23 || $minute < 0 || $minute > 59) {
            throw new \InvalidArgumentException(sprintf('%s "%02d:%02d" ist keine gueltige Uhrzeit.', $label, $hour, $minute));
        }
    }
}
