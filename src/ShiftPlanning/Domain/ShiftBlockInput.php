<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Domain;

use App\SharedKernel\Domain\TimeOfDay;
use App\SharedKernel\Domain\TimeRange;

final readonly class ShiftBlockInput
{
    public function __construct(
        public ?TimeOfDay $start = null,
        public ?TimeOfDay $end = null,
        public bool $endsAtMidnight = false,
    ) {
    }

    public static function fromTimeRange(TimeRange $range): self
    {
        return new self($range->start, $range->end, $range->endsAtMidnight);
    }

    public static function fromStrings(?string $start, ?string $end): self
    {
        $trimmedEnd = $end !== null ? trim($end) : '';
        if ($trimmedEnd === '24:00') {
            return new self(
                start: $start !== null && trim($start) !== '' ? TimeOfDay::fromString($start) : null,
                end: new TimeOfDay(0, 0),
                endsAtMidnight: true,
            );
        }

        return new self(
            start: $start !== null && trim($start) !== '' ? TimeOfDay::fromString($start) : null,
            end: $trimmedEnd !== '' ? TimeOfDay::fromString($trimmedEnd) : null,
        );
    }

    public function isEmpty(): bool
    {
        return $this->start === null && $this->end === null && !$this->endsAtMidnight;
    }

    public function isIncomplete(): bool
    {
        $hasEnd = $this->end !== null || $this->endsAtMidnight;

        return ($this->start === null) !== (!$hasEnd);
    }

    public function toTimeRange(): ?TimeRange
    {
        if ($this->start === null) {
            return null;
        }

        if ($this->endsAtMidnight) {
            return TimeRange::untilMidnight($this->start);
        }

        if ($this->end === null) {
            return null;
        }

        return new TimeRange($this->start, $this->end);
    }
}
