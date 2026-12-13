<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Domain;

final readonly class EmployeeWeekDraft
{
    public const int WORKDAYS_PER_WEEK = 5;

    /**
     * @param list<DailyShiftDraft> $days Exactly 5 daily drafts (Monday to Friday)
     */
    public function __construct(
        public ?string $employeeName,
        public array $days,
    ) {
        if (count($days) !== self::WORKDAYS_PER_WEEK) {
            throw new \InvalidArgumentException(sprintf('Employee week draft requires exactly 5 daily entries (Monday-Friday), got %d.', count($days)));
        }
    }
}
