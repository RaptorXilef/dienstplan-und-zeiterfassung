<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity;

use App\Identity\Domain\Kiosk\KioskRetentionPolicy;
use PHPUnit\Framework\TestCase;

final class KioskRetentionPolicyTest extends TestCase
{
    public function testComputesExpiryForDefaultCustomAndUnlimitedRetention(): void
    {
        $policy = new KioskRetentionPolicy();
        $now = new \DateTimeImmutable('2026-06-01 08:00:00', new \DateTimeZone('UTC'));

        $defaultExpiry = $policy->expiresAt($now, 30);
        self::assertSame('2026-07-01 08:00:00', $defaultExpiry?->format('Y-m-d H:i:s'));

        $shortExpiry = $policy->expiresAt($now, 7);
        self::assertSame('2026-06-08 08:00:00', $shortExpiry?->format('Y-m-d H:i:s'));

        $longExpiry = $policy->expiresAt($now, 90);
        self::assertSame('2026-08-30 08:00:00', $longExpiry?->format('Y-m-d H:i:s'));

        $unlimitedExpiry = $policy->expiresAt($now, null);
        self::assertNull($unlimitedExpiry);
    }

    public function testEvaluatesEnrollmentValidityAgainstClock(): void
    {
        $policy = new KioskRetentionPolicy();
        $now = new \DateTimeImmutable('2026-06-15 10:00:00', new \DateTimeZone('UTC'));

        self::assertTrue($policy->isEnrollmentValid(null, $now));
        self::assertTrue($policy->isEnrollmentValid($now->modify('+1 second'), $now));
        self::assertFalse($policy->isEnrollmentValid($now, $now));
        self::assertFalse($policy->isEnrollmentValid($now->modify('-1 minute'), $now));
    }

    public function testRejectsOutOfRangeRetentionDays(): void
    {
        $policy = new KioskRetentionPolicy();
        $now = new \DateTimeImmutable('2026-06-01 08:00:00', new \DateTimeZone('UTC'));

        $this->expectException(\InvalidArgumentException::class);
        $policy->expiresAt($now, 0);
    }
}
