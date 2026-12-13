<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity;

use App\Identity\Infrastructure\SystemOperations\CacheDeployRateLimiter;
use App\SharedKernel\Domain\ClockInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class CacheDeployRateLimiterTest extends TestCase
{
    public function testAllowsUpToFiveFailuresAndBlocksSixthWithRetryAfter(): void
    {
        $clock = new MutableDeployRateLimitClock(new \DateTimeImmutable('2026-12-13T19:00:00+00:00'));
        $limiter = new CacheDeployRateLimiter(new ArrayAdapter(), $clock);
        $ip = '203.0.113.42';

        $initial = $limiter->check($ip);
        self::assertTrue($initial->allowed);
        self::assertSame(5, $initial->remainingAttempts);
        self::assertSame(0, $initial->retryAfterSeconds);

        for ($attempt = 1; $attempt <= 4; ++$attempt) {
            $afterFailure = $limiter->recordFailure($ip);
            self::assertTrue($afterFailure->allowed);
            self::assertSame(5 - $attempt, $afterFailure->remainingAttempts);
            self::assertSame(0, $afterFailure->retryAfterSeconds);
        }

        // 5th failure fills the quota
        $fifth = $limiter->recordFailure($ip);
        self::assertFalse($fifth->allowed);
        self::assertSame(0, $fifth->remainingAttempts);
        self::assertSame(900, $fifth->retryAfterSeconds);

        // 6th check 120 seconds later is still blocked with remaining lockout time
        $clock->advanceSeconds(120);
        $sixthCheck = $limiter->check($ip);
        self::assertFalse($sixthCheck->allowed);
        self::assertSame(0, $sixthCheck->remainingAttempts);
        self::assertSame(780, $sixthCheck->retryAfterSeconds);

        // Different client IP remains unaffected
        $otherClient = $limiter->check('198.51.100.7');
        self::assertTrue($otherClient->allowed);
        self::assertSame(5, $otherClient->remainingAttempts);
    }

    public function testResetsOnExplicitResetAndAfterRollingWindowExpiry(): void
    {
        $clock = new MutableDeployRateLimitClock(new \DateTimeImmutable('2026-12-13T19:00:00+00:00'));
        $limiter = new CacheDeployRateLimiter(new ArrayAdapter(), $clock);
        $ip = '203.0.113.55';

        for ($attempt = 1; $attempt <= 5; ++$attempt) {
            $limiter->recordFailure($ip);
        }
        self::assertFalse($limiter->check($ip)->allowed);

        // Advancing exactly 15 minutes (900 seconds) expires the rolling window
        $clock->advanceSeconds(900);
        $afterWindow = $limiter->check($ip);
        self::assertTrue($afterWindow->allowed);
        self::assertSame(5, $afterWindow->remainingAttempts);
        self::assertSame(0, $afterWindow->retryAfterSeconds);

        // Record 3 failures and reset on valid token
        $limiter->recordFailure($ip);
        $limiter->recordFailure($ip);
        $limiter->recordFailure($ip);
        self::assertSame(2, $limiter->check($ip)->remainingAttempts);

        $limiter->reset($ip);
        $afterReset = $limiter->check($ip);
        self::assertTrue($afterReset->allowed);
        self::assertSame(5, $afterReset->remainingAttempts);
    }
}

final class MutableDeployRateLimitClock implements ClockInterface
{
    public function __construct(
        private \DateTimeImmutable $now,
    ) {
    }

    public function today(): \DateTimeImmutable
    {
        return $this->now->setTime(0, 0);
    }

    public function now(): \DateTimeImmutable
    {
        return $this->now;
    }

    public function advanceSeconds(int $seconds): void
    {
        $this->now = $this->now->modify(sprintf('+%d seconds', $seconds));
    }
}
