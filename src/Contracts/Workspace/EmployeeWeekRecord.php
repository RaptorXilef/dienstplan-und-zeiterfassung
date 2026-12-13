<?php

declare(strict_types=1);

namespace App\Contracts\Workspace;

use App\SharedKernel\Domain\StaffId;

final readonly class EmployeeWeekRecord
{
    /**
     * @var array<int, DayEntryRecord>
     */
    public array $days;

    /**
     * @param array<int, DayEntryRecord> $days
     */
    public function __construct(
        public StaffId $staffId,
        array $days = [],
        public ?int $weeklyWorkDaysOverride = null,
        public bool $extraRowVisible = false,
    ) {
        if ($weeklyWorkDaysOverride !== null && ($weeklyWorkDaysOverride < 1 || $weeklyWorkDaysOverride > 5)) {
            throw new \InvalidArgumentException(sprintf('Weekly work days override must be between 1 and 5, got %d.', $weeklyWorkDaysOverride));
        }

        $normalizedDays = [];
        foreach ($days as $dayKey => $entry) {
            if ($dayKey !== $entry->dayOfWeek) {
                throw new \InvalidArgumentException(sprintf('Day entry key %d does not match dayOfWeek %d.', $dayKey, $entry->dayOfWeek));
            }

            $normalizedDays[$dayKey] = $entry;
        }

        ksort($normalizedDays);
        $this->days = $normalizedDays;
    }
}
