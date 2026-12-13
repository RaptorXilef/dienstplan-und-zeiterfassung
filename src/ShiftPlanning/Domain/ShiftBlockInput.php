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
    ) {
    }

    public static function fromTimeRange(TimeRange $range): self
    {
        return new self($range->start, $range->end);
    }

    public static function fromStrings(?string $start, ?string $end): self
    {
        return new self(
            start: $start !== null && trim($start) !== '' ? TimeOfDay::fromString($start) : null,
            end: $end !== null && trim($end) !== '' ? TimeOfDay::fromString($end) : null,
        );
    }

    public function isEmpty(): bool
    {
        return $this->start === null && $this->end === null;
    }

    public function isIncomplete(): bool
    {
        return ($this->start === null) !== ($this->end === null);
    }

    public function isComplete(): bool
    {
        return $this->start !== null && $this->end !== null;
    }

    public function toTimeRange(): ?TimeRange
    {
        if ($this->start === null || $this->end === null) {
            return null;
        }

        return new TimeRange($this->start, $this->end);
    }
}
