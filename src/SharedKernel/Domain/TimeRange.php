<?php

declare(strict_types=1);

namespace App\SharedKernel\Domain;

final readonly class TimeRange implements \Stringable
{
    public function __construct(
        public TimeOfDay $start,
        public TimeOfDay $end,
    ) {
    }

    public static function fromStrings(string $start, string $end): self
    {
        return new self(
            TimeOfDay::fromString($start),
            TimeOfDay::fromString($end),
        );
    }

    public function isStartEqualToEnd(): bool
    {
        return $this->start->equals($this->end);
    }

    public function isEndBeforeStart(): bool
    {
        return $this->end->isBefore($this->start);
    }

    public function isValid(): bool
    {
        return $this->end->isAfter($this->start);
    }

    public function duration(): Minutes
    {
        if (!$this->isValid()) {
            return Minutes::zero();
        }

        return $this->start->differenceTo($this->end);
    }

    public function signedDuration(): Minutes
    {
        return $this->start->differenceTo($this->end);
    }

    public function overlaps(self $other): bool
    {
        if (!$this->isValid() || !$other->isValid()) {
            return false;
        }

        return $this->start->isBefore($other->end) && $other->start->isBefore($this->end);
    }

    public function isFollowedWithoutOverlapBy(self $next): bool
    {
        return $next->start->isAfterOrEqual($this->end);
    }

    public function gapTo(self $next): Minutes
    {
        return $this->end->differenceTo($next->start);
    }

    public function gapSecondsTo(self $next): int
    {
        return $this->gapTo($next)->toSeconds();
    }

    public function equals(self $other): bool
    {
        return $this->start->equals($other->start) && $this->end->equals($other->end);
    }

    public function format(): string
    {
        return sprintf('%s-%s', $this->start->format(), $this->end->format());
    }

    public function __toString(): string
    {
        return $this->format();
    }
}
