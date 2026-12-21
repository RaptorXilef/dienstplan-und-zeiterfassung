<?php

declare(strict_types=1);

namespace App\SharedKernel\Domain\Timeline;

final readonly class TimelineBlock
{
    public function __construct(
        public int $startMinutes,
        public int $endMinutes,
        public string $label,
    ) {
    }

    public static function fromHoursMinutes(
        int $startHour,
        int $startMinute,
        int $endHour,
        int $endMinute,
        string $label,
    ): self {
        return new self(
            startMinutes: ($startHour * 60) + $startMinute,
            endMinutes: ($endHour * 60) + $endMinute,
            label: $label,
        );
    }

    public function formatRange(): string
    {
        return sprintf(
            '%02d:%02d-%02d:%02d',
            intdiv($this->startMinutes, 60),
            $this->startMinutes % 60,
            intdiv($this->endMinutes, 60),
            $this->endMinutes % 60,
        );
    }
}
