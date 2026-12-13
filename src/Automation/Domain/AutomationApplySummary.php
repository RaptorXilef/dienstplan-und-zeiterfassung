<?php

declare(strict_types=1);

namespace App\Automation\Domain;

final readonly class AutomationApplySummary
{
    /**
     * @param list<string> $warnings
     */
    public function __construct(
        public int $appliedDays,
        public int $skippedAbsenceDays,
        public int $skippedHolidayDays,
        public int $skippedExistingDays,
        public int $skippedOutOfScopeRows,
        public array $warnings = [],
    ) {
    }
}
