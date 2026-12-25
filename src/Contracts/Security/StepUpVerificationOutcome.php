<?php

declare(strict_types=1);

namespace App\Contracts\Security;

final readonly class StepUpVerificationOutcome
{
    public function __construct(
        public bool $verified,
        public ?string $method = null,
        public ?string $errorMessage = null,
    ) {
    }

    public static function ok(string $method): self
    {
        return new self(verified: true, method: $method, errorMessage: null);
    }

    public static function failed(string $errorMessage): self
    {
        return new self(verified: false, method: null, errorMessage: $errorMessage);
    }
}
