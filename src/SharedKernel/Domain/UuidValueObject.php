<?php

declare(strict_types=1);

namespace App\SharedKernel\Domain;

abstract readonly class UuidValueObject implements \Stringable
{
    private const string UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    public string $value;

    final public function __construct(string $value)
    {
        $normalized = strtolower(trim($value));

        if (preg_match(self::UUID_PATTERN, $normalized) !== 1) {
            throw new \InvalidArgumentException(sprintf('Invalid UUID "%s" for %s.', $value, static::class));
        }

        $this->value = $normalized;
    }

    public static function fromString(string $value): static
    {
        return new static($value);
    }

    public function toString(): string
    {
        return $this->value;
    }

    public function equals(self $other): bool
    {
        return $other instanceof static && $this->value === $other->value;
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
