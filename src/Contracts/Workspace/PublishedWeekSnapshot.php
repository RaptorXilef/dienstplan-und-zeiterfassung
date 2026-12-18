<?php

declare(strict_types=1);

namespace App\Contracts\Workspace;

final readonly class PublishedWeekSnapshot
{
    /**
     * @var array<int, string>
     */
    public array $facilityDayNotices;

    /**
     * @param array<int, string>       $facilityDayNotices
     * @param list<EmployeeWeekRecord> $employeeRows
     */
    public function __construct(
        array $facilityDayNotices = [],
        public array $employeeRows = [],
    ) {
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
    }

    public static function fromWeekScheduleRecord(WeekScheduleRecord $week): self
    {
        return new self(
            facilityDayNotices: $week->facilityDayNotices,
            employeeRows: $week->employeeRows,
        );
    }

    public function toWeekScheduleRecord(
        int $weekNumber,
        ?\DateTimeImmutable $publishedAt = null,
        ?string $publishedByUserId = null,
    ): WeekScheduleRecord {
        return new WeekScheduleRecord(
            weekNumber: $weekNumber,
            facilityDayNotices: $this->facilityDayNotices,
            employeeRows: $this->employeeRows,
            publishedAt: $publishedAt,
            publishedByUserId: $publishedByUserId,
            publishedSnapshot: $this,
        );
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
