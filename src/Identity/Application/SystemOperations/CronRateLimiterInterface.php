<?php

declare(strict_types=1);

namespace App\Identity\Application\SystemOperations;

interface CronRateLimiterInterface
{
    public function check(string $clientKey): CronRateLimitStatus;

    public function recordFailure(string $clientKey): CronRateLimitStatus;

    public function reset(string $clientKey): void;
}
