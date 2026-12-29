<?php

declare(strict_types=1);

namespace App\Identity\Application\Security;

use App\SharedKernel\Domain\UserId;

interface AuthRateLimiterInterface
{
    public function checkLogin(string $rawEmail, string $clientIp): AuthRateLimitStatus;

    public function recordLoginFailure(string $rawEmail, string $clientIp): AuthRateLimitStatus;

    public function resetLogin(string $rawEmail, string $clientIp): void;

    public function checkMfa(UserId $userId, string $clientIp): AuthRateLimitStatus;

    public function recordMfaFailure(UserId $userId, string $clientIp): AuthRateLimitStatus;

    public function resetMfa(UserId $userId, string $clientIp): void;

    public function checkIpAction(string $bucket, string $clientIp, int $maxAttempts): AuthRateLimitStatus;

    public function recordIpActionFailure(string $bucket, string $clientIp, int $maxAttempts): AuthRateLimitStatus;

    public function resetIpAction(string $bucket, string $clientIp): void;
}
