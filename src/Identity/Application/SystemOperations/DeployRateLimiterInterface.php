<?php

declare(strict_types=1);

namespace App\Identity\Application\SystemOperations;

interface DeployRateLimiterInterface
{
    public function check(string $clientKey): DeployRateLimitStatus;

    public function recordFailure(string $clientKey): DeployRateLimitStatus;

    public function reset(string $clientKey): void;
}
