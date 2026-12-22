<?php

declare(strict_types=1);

namespace App\SharedKernel\Domain;

final readonly class TimeRange implements \Stringable
{
    public const int MINUTES_PER_DAY = 1440;

    public function __construct(
        public TimeOfDay $start,
        public TimeOfDay $end,
        public bool $endsAtMidnight = false,
    ) {
    }

    public static function untilMidnight(TimeOfDay $start): self
    {
        return new self($start, new TimeOfDay(0, 0), true);
    }

    public static function fromStrings(string $start, string $end): self
    {
        if (trim($end) === '24:00') {
            return self::untilMidnight(TimeOfDay::fromString($start));
        }

        return new self(
            TimeOfDay::fromString($start),
            TimeOfDay::fromString($end),
        );
    }

    public function endMinutes(): int
    {
        return $this->endsAtMidnight ? self::MINUTES_PER_DAY : $this->end->toMinutesSinceMidnight();
    }

    public function isStartEqualToEnd(): bool
    {
        return !$this->endsAtMidnight && $this->start->equals($this->end);
    }

    public function isEndBeforeStart(): bool
    {
        return !$this->endsAtMidnight && $this->end->isBefore($this->start);
    }

    public function isValid(): bool
    {
        return $this->endsAtMidnight || $this->end->isAfter($this->start);
    }

    public function duration(): Minutes
    {
        if (!$this->isValid()) {
            return Minutes::zero();
        }

        if ($this->endsAtMidnight) {
            return Minutes::fromInt(self::MINUTES_PER_DAY - $this->start->toMinutesSinceMidnight());
        }

        return $this->start->differenceTo($this->end);
    }

    public function signedDuration(): Minutes
    {
        if ($this->endsAtMidnight) {
            return Minutes::fromInt(self::MINUTES_PER_DAY - $this->start->toMinutesSinceMidnight());
        }

        return $this->start->differenceTo($this->end);
    }

    public function overlaps(self $other): bool
    {
        if (!$this->isValid() || !$other->isValid()) {
            return false;
        }

        return $this->start->toMinutesSinceMidnight() < $other->endMinutes()
            && $other->start->toMinutesSinceMidnight() < $this->endMinutes();
    }

    public function isFollowedWithoutOverlapBy(self $next): bool
    {
        return $next->start->toMinutesSinceMidnight() >= $this->endMinutes();
    }

    public function gapTo(self $next): Minutes
    {
        return Minutes::fromInt($next->start->toMinutesSinceMidnight() - $this->endMinutes());
    }

    public function gapSecondsTo(self $next): int
    {
        return $this->gapTo($next)->toSeconds();
    }

    public function equals(self $other): bool
    {
        if ($this->endsAtMidnight !== $other->endsAtMidnight || !$this->start->equals($other->start)) {
            return false;
        }

        return $this->endsAtMidnight || $this->end->equals($other->end);
    }

    public function format(): string
    {
        if ($this->endsAtMidnight) {
            return sprintf('%s-24:00', $this->start->format());
        }

        return sprintf('%s-%s', $this->start->format(), $this->end->format());
    }

    public function __toString(): string
    {
        return $this->format();
    }
}
