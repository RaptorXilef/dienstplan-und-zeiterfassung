<?php

declare(strict_types=1);

namespace App\SharedKernel\Domain;

final readonly class TimeOfDay implements \Stringable
{
    public const int MIN_HOUR = 0;
    public const int MAX_HOUR = 23;
    public const int MIN_MINUTE = 0;
    public const int MAX_MINUTE = 59;
    public const int MAX_MINUTES_SINCE_MIDNIGHT = 1439;

    public function __construct(
        public int $hour,
        public int $minute,
    ) {
        if ($hour < self::MIN_HOUR || $hour > self::MAX_HOUR) {
            throw new \InvalidArgumentException(sprintf('Hour must be between 0 and 23, got %d.', $hour));
        }

        if ($minute < self::MIN_MINUTE || $minute > self::MAX_MINUTE) {
            throw new \InvalidArgumentException(sprintf('Minute must be between 0 and 59, got %d.', $minute));
        }
    }

    public static function fromMinutesSinceMidnight(int $minutes): self
    {
        if ($minutes < 0 || $minutes > self::MAX_MINUTES_SINCE_MIDNIGHT) {
            throw new \InvalidArgumentException(sprintf('Minutes since midnight must be between 0 and 1439, got %d.', $minutes));
        }

        return new self(intdiv($minutes, 60), $minutes % 60);
    }

    public static function fromString(string $time): self
    {
        $trimmed = trim($time);

        if (!preg_match('/^(\d{1,2}):(\d{2})$/', $trimmed, $matches)) {
            throw new \InvalidArgumentException(sprintf('Invalid time of day format "%s". Expected HH:MM.', $time));
        }

        return new self((int) $matches[1], (int) $matches[2]);
    }

    public function toMinutesSinceMidnight(): int
    {
        return ($this->hour * 60) + $this->minute;
    }

    public function toSecondsSinceMidnight(): int
    {
        return $this->toMinutesSinceMidnight() * 60;
    }

    public function differenceTo(self $other): Minutes
    {
        return new Minutes($other->toMinutesSinceMidnight() - $this->toMinutesSinceMidnight());
    }

    public function isBefore(self $other): bool
    {
        return $this->toMinutesSinceMidnight() < $other->toMinutesSinceMidnight();
    }

    public function isBeforeOrEqual(self $other): bool
    {
        return $this->toMinutesSinceMidnight() <= $other->toMinutesSinceMidnight();
    }

    public function isAfter(self $other): bool
    {
        return $this->toMinutesSinceMidnight() > $other->toMinutesSinceMidnight();
    }

    public function isAfterOrEqual(self $other): bool
    {
        return $this->toMinutesSinceMidnight() >= $other->toMinutesSinceMidnight();
    }

    public function equals(self $other): bool
    {
        return $this->hour === $other->hour && $this->minute === $other->minute;
    }

    public function compareTo(self $other): int
    {
        return $this->toMinutesSinceMidnight() <=> $other->toMinutesSinceMidnight();
    }

    public function format(): string
    {
        return sprintf('%02d:%02d', $this->hour, $this->minute);
    }

    public function __toString(): string
    {
        return $this->format();
    }
}
