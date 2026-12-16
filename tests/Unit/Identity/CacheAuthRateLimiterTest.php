<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity;

use App\Identity\Infrastructure\Security\CacheAuthRateLimiter;
use App\SharedKernel\Domain\UserId;
use App\Tests\Support\MutableClock;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class CacheAuthRateLimiterTest extends TestCase
{
    public function testLoginLockoutTriggersAfterFiveFailedAttemptsAndExpiresAfterFifteenMinutes(): void
    {
        $clock = new MutableClock();
        $baseTime = new \DateTimeImmutable('2026-12-16 10:00:00', new \DateTimeZone('Europe/Berlin'));
        $clock->setNow($baseTime);

        $limiter = new CacheAuthRateLimiter(new ArrayAdapter(), $clock);

        $initial = $limiter->checkLogin('tester@example.test', '198.51.100.10');
        self::assertTrue($initial->allowed);
        self::assertSame(5, $initial->remainingAttempts);
        self::assertSame(0, $initial->retryAfterSeconds);

        for ($i = 1; $i <= 4; ++$i) {
            $status = $limiter->recordLoginFailure('TESTER@example.test', '198.51.100.10');
            self::assertTrue($status->allowed);
            self::assertSame(5 - $i, $status->remainingAttempts);
        }

        $fifth = $limiter->recordLoginFailure('tester@example.test', '198.51.100.10');
        self::assertFalse($fifth->allowed);
        self::assertSame(0, $fifth->remainingAttempts);
        self::assertSame(900, $fifth->retryAfterSeconds);

        $blocked = $limiter->checkLogin('tester@example.test', '198.51.100.10');
        self::assertFalse($blocked->allowed);
        self::assertGreaterThan(0, $blocked->retryAfterSeconds);

        // Other email from same IP is still allowed until IP ceiling is reached.
        self::assertTrue($limiter->checkLogin('other@example.test', '198.51.100.10')->allowed);

        // Advance 14m59s: still blocked.
        $clock->setNow($baseTime->modify('+899 seconds'));
        self::assertFalse($limiter->checkLogin('tester@example.test', '198.51.100.10')->allowed);

        // Advance 15m00s: unblocked cleanly.
        $clock->setNow($baseTime->modify('+900 seconds'));
        $unblocked = $limiter->checkLogin('tester@example.test', '198.51.100.10');
        self::assertTrue($unblocked->allowed);
        self::assertSame(5, $unblocked->remainingAttempts);
    }

    public function testLoginResetClearsAccountFailuresAndIpCeilingProtectsAcrossEmails(): void
    {
        $clock = new MutableClock();
        $clock->setNow(new \DateTimeImmutable('2026-12-16 11:00:00', new \DateTimeZone('Europe/Berlin')));

        $limiter = new CacheAuthRateLimiter(new ArrayAdapter(), $clock);

        for ($i = 0; $i < 5; ++$i) {
            $limiter->recordLoginFailure('reset@example.test', '198.51.100.20');
        }
        self::assertFalse($limiter->checkLogin('reset@example.test', '198.51.100.20')->allowed);

        $limiter->resetLogin('reset@example.test', '198.51.100.20');
        self::assertTrue($limiter->checkLogin('reset@example.test', '198.51.100.20')->allowed);

        // Trigger global IP ceiling (20 attempts across distinct emails from one IP).
        for ($i = 1; $i <= 20; ++$i) {
            $limiter->recordLoginFailure(sprintf('user%d@example.test', $i), '198.51.100.99');
        }

        $ipBlocked = $limiter->checkLogin('brand-new@example.test', '198.51.100.99');
        self::assertFalse($ipBlocked->allowed);
        self::assertSame(0, $ipBlocked->remainingAttempts);
        self::assertSame(900, $ipBlocked->retryAfterSeconds);
    }

    public function testMfaRateLimiterLocksAfterFiveFailuresAndResetsOnSuccess(): void
    {
        $clock = new MutableClock();
        $baseTime = new \DateTimeImmutable('2026-12-16 12:00:00', new \DateTimeZone('Europe/Berlin'));
        $clock->setNow($baseTime);

        $limiter = new CacheAuthRateLimiter(new ArrayAdapter(), $clock);
        $userId = UserId::fromString('01950000-0000-7000-8000-000000000001');

        for ($i = 1; $i <= 4; ++$i) {
            $status = $limiter->recordMfaFailure($userId, '198.51.100.30');
            self::assertTrue($status->allowed);
            self::assertSame(5 - $i, $status->remainingAttempts);
        }

        $locked = $limiter->recordMfaFailure($userId, '198.51.100.30');
        self::assertFalse($locked->allowed);
        self::assertSame(900, $locked->retryAfterSeconds);

        $limiter->resetMfa($userId, '198.51.100.30');
        self::assertTrue($limiter->checkMfa($userId, '198.51.100.30')->allowed);
    }
}
