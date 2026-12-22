<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Domain;

/**
 * Privacy-safe per-day availability view for employees.
 * Never exposes other employees' names or absence reasons.
 */
final readonly class CapacityCalendarDay
{
    public const string STATUS_OPEN = 'open';
    public const string STATUS_TIGHT = 'tight';
    public const string STATUS_FULL = 'full';
    public const string STATUS_HOLIDAY = 'holiday';

    public function __construct(
        public string $date,
        public string $dateLabel,
        public string $weekdayShort,
        public string $status,
        public ?string $activeRuleName,
        public ?int $areaFreeSlots,
        public ?int $areaMaxAllowed,
        public ?int $facilityFreeSlots,
        public ?int $facilityMaxAllowed,
        public string $availabilityLabel,
        public ?string $ownStatus = null,
        public ?string $ownLabel = null,
        public ?string $ownRequestId = null,
        public ?string $ownSickRecordId = null,
        public bool $canRequestCancellation = false,
        public ?string $ownRequestRange = null,
        public ?string $ownRequestDisplayLabel = null,
    ) {
    }
}
