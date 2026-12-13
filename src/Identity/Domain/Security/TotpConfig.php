<?php

declare(strict_types=1);

namespace App\Identity\Domain\Security;

final readonly class TotpConfig
{
    /**
     * @var list<int>
     */
    public const array ALLOWED_DIGITS = [6, 8];

    /**
     * @var list<int>
     */
    public const array ALLOWED_PERIODS = [30, 60];

    public function __construct(
        public TotpAlgorithm $algorithm = TotpAlgorithm::Sha1,
        public int $digits = 6,
        public int $period = 30,
    ) {
        if (!in_array($this->digits, self::ALLOWED_DIGITS, true)) {
            throw new \InvalidArgumentException(sprintf('Unsupported TOTP digits "%d". Allowed values: 6, 8.', $this->digits));
        }

        if (!in_array($this->period, self::ALLOWED_PERIODS, true)) {
            throw new \InvalidArgumentException(sprintf('Unsupported TOTP period "%d". Allowed values: 30, 60.', $this->period));
        }
    }

    public static function default(): self
    {
        return new self(TotpAlgorithm::Sha1, 6, 30);
    }

    public static function fromPrimitives(string $algorithm, int $digits, int $period = 30): self
    {
        $resolvedAlgorithm = TotpAlgorithm::tryFrom(strtolower(trim($algorithm)));
        if ($resolvedAlgorithm === null) {
            throw new \InvalidArgumentException(sprintf('Unsupported TOTP algorithm "%s".', $algorithm));
        }

        return new self($resolvedAlgorithm, $digits, $period);
    }

    public function equals(self $other): bool
    {
        return $this->algorithm === $other->algorithm
            && $this->digits === $other->digits
            && $this->period === $other->period;
    }

    /**
     * @return array{algorithm: string, digits: int, period: int}
     */
    public function toArray(): array
    {
        return [
            'algorithm' => $this->algorithm->value,
            'digits' => $this->digits,
            'period' => $this->period,
        ];
    }
}
