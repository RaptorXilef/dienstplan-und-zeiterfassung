<?php

declare(strict_types=1);

namespace App\Identity\Application\SystemOperations;

final readonly class DeployRateLimitStatus
{
    public function __construct(
        public bool $allowed,
        public int $remainingAttempts,
        public int $retryAfterSeconds,
    ) {
    }
}
