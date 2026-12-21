<?php

declare(strict_types=1);

namespace App\SharedKernel\Domain\Timeline;

use App\SharedKernel\Domain\WorkLocation;

final readonly class TimelineSegment
{
    public function __construct(
        public int $startMinutes,
        public ?int $endMinutes,
        public WorkLocation $workLocation = WorkLocation::OnSite,
        public ?string $startLabel = null,
        public ?string $endLabel = null,
    ) {
    }

    public static function fromHoursMinutes(
        int $startHour,
        int $startMinute,
        ?int $endHour,
        ?int $endMinute,
        WorkLocation $workLocation = WorkLocation::OnSite,
    ): self {
        $startMinutes = ($startHour * 60) + $startMinute;
        $endMinutes = ($endHour !== null && $endMinute !== null)
            ? ($endHour * 60) + $endMinute
            : null;

        return new self(
            startMinutes: $startMinutes,
            endMinutes: $endMinutes,
            workLocation: $workLocation,
        );
    }

    public function isOpen(): bool
    {
        return $this->endMinutes === null;
    }

    public function resolvedStartLabel(): string
    {
        if ($this->startLabel !== null && $this->startLabel !== '') {
            return $this->startLabel;
        }

        return sprintf('%02d:%02d', intdiv($this->startMinutes, 60), $this->startMinutes % 60);
    }

    public function resolvedEndLabel(): string
    {
        if ($this->endLabel !== null && $this->endLabel !== '') {
            return $this->endLabel;
        }

        if ($this->endMinutes === null) {
            return 'laufend';
        }

        return sprintf('%02d:%02d', intdiv($this->endMinutes, 60), $this->endMinutes % 60);
    }
}
