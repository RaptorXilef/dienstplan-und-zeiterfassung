<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\SystemOperations;

use App\Contracts\Security\CronFailureRateLimiterInterface;
use App\Contracts\Security\CronRateLimitResult;
use App\Identity\Application\SystemOperations\CronRateLimiterInterface;

final readonly class CronFailureRateLimiterAdapter implements CronFailureRateLimiterInterface
{
    public function __construct(
        private CronRateLimiterInterface $rateLimiter,
    ) {
    }

    public function checkRateLimit(string $clientKey): CronRateLimitResult
    {
        $status = $this->rateLimiter->check($clientKey);

        return new CronRateLimitResult(
            allowed: $status->allowed,
            remainingAttempts: $status->remainingAttempts,
            retryAfterSeconds: $status->retryAfterSeconds,
        );
    }

    public function recordFailedAttempt(string $clientKey): CronRateLimitResult
    {
        $status = $this->rateLimiter->recordFailure($clientKey);

        return new CronRateLimitResult(
            allowed: $status->allowed,
            remainingAttempts: $status->remainingAttempts,
            retryAfterSeconds: $status->retryAfterSeconds,
        );
    }

    public function clearFailures(string $clientKey): void
    {
        $this->rateLimiter->reset($clientKey);
    }
}
