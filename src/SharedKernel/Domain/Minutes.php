<?php

declare(strict_types=1);

namespace App\SharedKernel\Domain;

final readonly class Minutes implements \Stringable
{
    public function __construct(
        public int $value,
    ) {
    }

    public static function zero(): self
    {
        return new self(0);
    }

    public static function fromInt(int $minutes): self
    {
        return new self($minutes);
    }

    public static function fromHours(int $hours): self
    {
        return new self($hours * 60);
    }

    public static function fromHoursAndMinutes(int $hours, int $minutes): self
    {
        if ($hours < 0 || $minutes < 0) {
            throw new \InvalidArgumentException('Hours and minutes must be non-negative. Use negate() or fromInt() for negative durations.');
        }

        return new self(($hours * 60) + $minutes);
    }

    public static function fromDecimalHours(float $hours): self
    {
        if (!is_finite($hours)) {
            throw new \InvalidArgumentException('Decimal hours must be a finite number.');
        }

        return new self((int) round($hours * 60.0));
    }

    public static function fromFormatted(string $formatted): self
    {
        $trimmed = trim($formatted);

        if (!preg_match('/^([+-])?(\d+):([0-5]\d)$/', $trimmed, $matches)) {
            throw new \InvalidArgumentException(sprintf('Invalid HH:MM duration format "%s".', $formatted));
        }

        $sign = $matches[1] === '-' ? -1 : 1;
        $hours = (int) $matches[2];
        $minutes = (int) $matches[3];

        return new self($sign * (($hours * 60) + $minutes));
    }

    public function toInt(): int
    {
        return $this->value;
    }

    public function toSeconds(): int
    {
        return $this->value * 60;
    }

    public function toDecimalHours(?int $precision = null): float
    {
        $hours = $this->value / 60.0;

        if ($precision === null) {
            return $hours;
        }

        return round($hours, $precision);
    }

    public function format(): string
    {
        $prefix = $this->value < 0 ? '-' : '';
        $absolute = abs($this->value);
        $hours = intdiv($absolute, 60);
        $minutes = $absolute % 60;

        return sprintf('%s%02d:%02d', $prefix, $hours, $minutes);
    }

    public function formatSigned(): string
    {
        if ($this->value > 0) {
            return '+'.$this->format();
        }

        return $this->format();
    }

    public function add(self $other): self
    {
        return new self($this->value + $other->value);
    }

    public function subtract(self $other): self
    {
        return new self($this->value - $other->value);
    }

    public function multiply(float $factor): self
    {
        if (!is_finite($factor)) {
            throw new \InvalidArgumentException('Multiplier must be a finite number.');
        }

        return new self((int) round($this->value * $factor));
    }

    public function negate(): self
    {
        return new self(-$this->value);
    }

    public function abs(): self
    {
        return new self(abs($this->value));
    }

    public function max(self $other): self
    {
        return $this->value >= $other->value ? $this : $other;
    }

    public function min(self $other): self
    {
        return $this->value <= $other->value ? $this : $other;
    }

    public function isZero(): bool
    {
        return $this->value === 0;
    }

    public function isPositive(): bool
    {
        return $this->value > 0;
    }

    public function isNegative(): bool
    {
        return $this->value < 0;
    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }

    public function isGreaterThan(self $other): bool
    {
        return $this->value > $other->value;
    }

    public function isGreaterThanOrEqual(self $other): bool
    {
        return $this->value >= $other->value;
    }

    public function isLessThan(self $other): bool
    {
        return $this->value < $other->value;
    }

    public function isLessThanOrEqual(self $other): bool
    {
        return $this->value <= $other->value;
    }

    public function compareTo(self $other): int
    {
        return $this->value <=> $other->value;
    }

    public function __toString(): string
    {
        return $this->format();
    }
}
