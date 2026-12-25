<?php

declare(strict_types=1);

namespace App\Contracts\Security;

final readonly class CronRateLimitResult
{
    public function __construct(
        public bool $allowed,
        public int $remainingAttempts,
        public int $retryAfterSeconds,
    ) {
    }
}
