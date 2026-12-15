<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity;

use App\Identity\Infrastructure\Security\CacheKioskPinRateLimiter;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\UserId;
use App\Tests\Support\MutableClock;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class CacheKioskPinRateLimiterTest extends TestCase
{
    public function testLocksAfterFiveFailuresAndResetsOnSuccessOrWindowExpiry(): void
    {
        $utc = new \DateTimeZone('UTC');
        $clock = new MutableClock();
        $clock->setNow(new \DateTimeImmutable('2026-06-15 08:00:00', $utc));
        $limiter = new CacheKioskPinRateLimiter(new ArrayAdapter(), $clock);

        $facilityId = FacilityId::fromString('0194a3b2-c4d5-7e8f-9a0b-0000000010c1');
        $userId = UserId::fromString('0194a3b2-c4d5-7e8f-9a0b-0000000010c2');
        $ip = '127.0.0.1';

        $initial = $limiter->check($facilityId, $userId, $ip);
        self::assertTrue($initial->allowed);
        self::assertSame(5, $initial->remainingAttempts);

        for ($i = 1; $i <= 4; ++$i) {
            $status = $limiter->recordFailure($facilityId, $userId, $ip);
            self::assertTrue($status->allowed);
            self::assertSame(5 - $i, $status->remainingAttempts);
        }

        $fifth = $limiter->recordFailure($facilityId, $userId, $ip);
        self::assertFalse($fifth->allowed);
        self::assertSame(0, $fifth->remainingAttempts);
        self::assertSame(900, $fifth->retryAfterSeconds);

        // Still locked 5 minutes later
        $clock->setNow(new \DateTimeImmutable('2026-06-15 08:05:00', $utc));
        $lockedCheck = $limiter->check($facilityId, $userId, $ip);
        self::assertFalse($lockedCheck->allowed);
        self::assertSame(600, $lockedCheck->retryAfterSeconds);

        // Unlocked after 15 minutes
        $clock->setNow(new \DateTimeImmutable('2026-06-15 08:15:01', $utc));
        $expiredCheck = $limiter->check($facilityId, $userId, $ip);
        self::assertTrue($expiredCheck->allowed);
        self::assertSame(5, $expiredCheck->remainingAttempts);

        // Lock again and verify explicit reset clears lockout immediately
        for ($i = 0; $i < 5; ++$i) {
            $limiter->recordFailure($facilityId, $userId, $ip);
        }
        self::assertFalse($limiter->check($facilityId, $userId, $ip)->allowed);

        $limiter->reset($facilityId, $userId, $ip);
        self::assertTrue($limiter->check($facilityId, $userId, $ip)->allowed);
    }
}
