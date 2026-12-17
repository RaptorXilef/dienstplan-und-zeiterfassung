<?php

declare(strict_types=1);

namespace App\Reporting\Application\EmployeeTimesheet;

final readonly class TimesheetOvertimeCreditView
{
    public function __construct(
        public string $id,
        public string $creditDateIso,
        public string $creditDateLabel,
        public int $minutes,
        public string $formattedSignedDuration,
        public float $decimalHours,
        public string $reason,
        public string $grantedByName,
        public string $grantedAtFormatted,
        public bool $isActive,
        public ?string $revokedAtFormatted = null,
        public ?string $revokedByName = null,
        public ?string $revocationReason = null,
    ) {
    }
}
