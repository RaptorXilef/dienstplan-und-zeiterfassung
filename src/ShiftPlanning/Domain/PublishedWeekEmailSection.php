<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Domain;

use App\Contracts\Workspace\EmployeeWeekRecord;
use App\SharedKernel\Domain\IsoWeek;

/**
 * Pure domain value object describing one ISO week section inside a bundled multi-week release email.
 */
final readonly class PublishedWeekEmailSection
{
    /**
     * @param array<string, EmployeeWeekRecord> $rowsByStaffId
     * @param array<int, string>                $facilityDayNotices
     */
    public function __construct(
        public IsoWeek $isoWeek,
        public array $rowsByStaffId,
        public array $facilityDayNotices = [],
        public ?string $changeSummary = null,
        public bool $wasRepublish = false,
    ) {
    }
}
