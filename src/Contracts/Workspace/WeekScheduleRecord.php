<?php

declare(strict_types=1);

namespace App\Contracts\Workspace;

final readonly class WeekScheduleRecord
{
    /**
     * @var array<int, string>
     */
    public array $facilityDayNotices;

    /**
     * @var list<EmployeeWeekRecord>
     */
    public array $employeeRows;

    /**
     * @param array<int, string>       $facilityDayNotices
     * @param list<EmployeeWeekRecord> $employeeRows
     */
    public function __construct(
        public int $weekNumber,
        array $facilityDayNotices = [],
        array $employeeRows = [],
    ) {
        if ($weekNumber < 1 || $weekNumber > 53) {
            throw new \InvalidArgumentException(sprintf('Week number must be between 1 and 53, got %d.', $weekNumber));
        }

        $normalizedNotices = [];
        foreach ($facilityDayNotices as $day => $notice) {
            if ($day < 1 || $day > 7) {
                throw new \InvalidArgumentException(sprintf('Facility day notice key must be between 1 and 7, got %d.', $day));
            }

            $trimmedNotice = trim($notice);
            if ($trimmedNotice !== '') {
                $normalizedNotices[$day] = $trimmedNotice;
            }
        }

        ksort($normalizedNotices);
        $this->facilityDayNotices = $normalizedNotices;
        $this->employeeRows = $employeeRows;
    }

    public function hasWeekendEntries(): bool
    {
        if (isset($this->facilityDayNotices[6]) || isset($this->facilityDayNotices[7])) {
            return true;
        }

        foreach ($this->employeeRows as $row) {
            if (isset($row->days[6]) || isset($row->days[7])) {
                return true;
            }
        }

        return false;
    }
}
