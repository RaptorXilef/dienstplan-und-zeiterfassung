<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Domain;

final readonly class AnnualCalendarDay
{
    public const string STATUS_HOLIDAY = 'holiday';
    public const string STATUS_NONE = 'none';
    public const string STATUS_OPEN = 'open';
    public const string STATUS_TIGHT = 'tight';
    public const string STATUS_REACHED = 'reached';

    /**
     * @param array<string, int>               $approvedByCategory
     * @param list<AnnualCalendarAbsenceEntry> $entries
     */
    public function __construct(
        public string $dateIso,
        public string $dateGerman,
        public string $weekdayShort,
        public int $dayOfMonth,
        public bool $isWeekend,
        public bool $isHoliday,
        public ?string $holidayLabel,
        public string $status,
        public int $approvedCount,
        public int $quotaCount,
        public int $sickCount,
        public int $pendingCount,
        public array $approvedByCategory,
        public ?AnnualCalendarRuleStatus $ruleStatus,
        public array $entries,
        public string $compactBadgeText,
        public string $ariaLabel,
        public bool $isToday = false,
    ) {
    }
}
