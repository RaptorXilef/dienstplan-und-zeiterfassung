<?php

declare(strict_types=1);

namespace App\Identity\Application\Security;

final readonly class AuthRateLimitStatus
{
    public function __construct(
        public bool $allowed,
        public int $remainingAttempts,
        public int $retryAfterSeconds,
    ) {
    }
}
