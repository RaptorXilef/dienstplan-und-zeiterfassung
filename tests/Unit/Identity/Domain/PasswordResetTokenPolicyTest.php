<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity\Domain;

use App\Identity\Domain\PasswordResetTokenPolicy;
use PHPUnit\Framework\TestCase;

final class PasswordResetTokenPolicyTest extends TestCase
{
    public function testGeneratesValid64HexTokenAndHashesWithSha256(): void
    {
        $policy = new PasswordResetTokenPolicy();
        $rawToken = $policy->generateRawToken();

        self::assertSame(64, strlen($rawToken));
        self::assertTrue($policy->isValidRawTokenFormat($rawToken));
        self::assertSame(hash('sha256', $rawToken), $policy->hashToken($rawToken));
        self::assertTrue($policy->hashesMatch($policy->hashToken($rawToken), hash('sha256', $rawToken)));
        self::assertFalse($policy->hashesMatch($policy->hashToken($rawToken), hash('sha256', 'different')));
    }

    public function testRejectsInvalidTokenFormats(): void
    {
        $policy = new PasswordResetTokenPolicy();

        self::assertFalse($policy->isValidRawTokenFormat(''));
        self::assertFalse($policy->isValidRawTokenFormat('abc123'));
        self::assertFalse($policy->isValidRawTokenFormat(str_repeat('g', 64)));
        self::assertFalse($policy->isValidRawTokenFormat(str_repeat('A', 64)));
        self::assertFalse($policy->isValidRawTokenFormat(str_repeat('a', 63)));
        self::assertFalse($policy->isValidRawTokenFormat(str_repeat('a', 65)));
    }

    public function testEnforcesSixtyMinuteExpirationBoundary(): void
    {
        $policy = new PasswordResetTokenPolicy();
        $createdAt = new \DateTimeImmutable('2026-12-16 10:00:00', new \DateTimeZone('UTC'));
        $expiresAt = $policy->calculateExpiresAt($createdAt);

        self::assertSame('2026-12-16 11:00:00', $expiresAt->format('Y-m-d H:i:s'));
        self::assertFalse($policy->isExpired($expiresAt, new \DateTimeImmutable('2026-12-16 10:59:59', new \DateTimeZone('UTC'))));
        self::assertTrue($policy->isExpired($expiresAt, new \DateTimeImmutable('2026-12-16 11:00:00', new \DateTimeZone('UTC'))));
        self::assertTrue($policy->isExpired($expiresAt, new \DateTimeImmutable('2026-12-16 11:00:01', new \DateTimeZone('UTC'))));
    }
}
