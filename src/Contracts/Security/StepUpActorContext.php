<?php

declare(strict_types=1);

namespace App\Contracts\Security;

final readonly class StepUpActorContext
{
    public function __construct(
        public bool $hasTotp,
        public int $totpDigits,
        public bool $hasPasskeys,
    ) {
    }

    public function hasAnySecondFactor(): bool
    {
        return $this->hasTotp || $this->hasPasskeys;
    }
}
