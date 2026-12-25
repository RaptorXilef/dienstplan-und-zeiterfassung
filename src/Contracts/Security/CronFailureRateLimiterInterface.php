<?php

declare(strict_types=1);

namespace App\Contracts\Security;

interface CronFailureRateLimiterInterface
{
    public function checkRateLimit(string $clientKey): CronRateLimitResult;

    public function recordFailedAttempt(string $clientKey): CronRateLimitResult;

    public function clearFailures(string $clientKey): void;
}
