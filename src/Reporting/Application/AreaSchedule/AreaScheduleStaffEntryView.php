<?php

declare(strict_types=1);

namespace App\Reporting\Application\AreaSchedule;

final readonly class AreaScheduleStaffEntryView
{
    /**
     * @param array<int, AreaScheduleDayCellView> $days
     */
    public function __construct(
        public string $staffId,
        public string $displayName,
        public bool $isActive,
        public array $days,
        public ?string $shortName = null,
    ) {
    }

    public function effectiveLabel(bool $useShortNames): string
    {
        if ($useShortNames && $this->shortName !== null && $this->shortName !== '') {
            return $this->shortName;
        }

        return $this->displayName;
    }
}
