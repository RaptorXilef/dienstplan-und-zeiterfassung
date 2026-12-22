<?php

declare(strict_types=1);

namespace App\Facility\Application\ManageScheduleCodes;

use App\SharedKernel\Domain\ScheduleCodeCounter;
use App\SharedKernel\Domain\ScheduleCodeEffect;

final readonly class ScheduleCodeInput
{
    /**
     * @param list<string> $aliases
     */
    public function __construct(
        public string $code,
        public string $fullName,
        public ScheduleCodeEffect $effect,
        public ScheduleCodeCounter $counter,
        public float $counterDelta,
        public float $absenceFraction,
        public bool $isSensitive,
        public ?string $textColorHex,
        public ?string $badgeBackgroundHex,
        public array $aliases = [],
        public int $sortOrder = 0,
        public bool $isActive = true,
        public bool $requestableOnAbsenceHub = false,
        public bool $showInAnnualSummary = false,
    ) {
    }
}
