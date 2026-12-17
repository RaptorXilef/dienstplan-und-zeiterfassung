<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Domain;

final readonly class EmployeeWeekDraft
{
    public const int WORKDAYS_PER_WEEK = 5;
    public const int DAYS_PER_WEEK = 7;

    /**
     * @param list<DailyShiftDraft> $days 5 (Monday to Friday) or 7 (Monday to Sunday) daily drafts
     */
    public function __construct(
        public ?string $employeeName,
        public array $days,
    ) {
        $dayCount = count($days);
        if ($dayCount !== self::WORKDAYS_PER_WEEK && $dayCount !== self::DAYS_PER_WEEK) {
            throw new \InvalidArgumentException(sprintf('Employee week draft requires 5 (Monday-Friday) or 7 (Monday-Sunday) daily entries, got %d.', $dayCount));
        }
    }
}
