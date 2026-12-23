<?php

declare(strict_types=1);

namespace App\Tests\Unit\Security;

use App\Contracts\Security\IdleTimeoutPolicy;
use App\Contracts\Security\IdleTimeoutSettingsDto;
use App\Contracts\Security\UserRole;
use App\Identity\Infrastructure\Persistence\Entity\UserEntity;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\UserId;
use PHPUnit\Framework\TestCase;

final class IdleTimeoutPolicyTest extends TestCase
{
    public function testDefaultSettingsAreValid(): void
    {
        $defaults = IdleTimeoutPolicy::defaultSettings();

        self::assertSame(30, $defaults->minSeconds);
        self::assertSame(1800, $defaults->maxSeconds);
        self::assertSame(900, $defaults->normalDefaultSeconds);
        self::assertSame(60, $defaults->kioskDefaultSeconds);
        self::assertSame(30, $defaults->warningDefaultSeconds);

        $validated = IdleTimeoutPolicy::assertValidGlobalSettings(
            minSeconds: $defaults->minSeconds,
            maxSeconds: $defaults->maxSeconds,
            normalDefaultSeconds: $defaults->normalDefaultSeconds,
            kioskDefaultSeconds: $defaults->kioskDefaultSeconds,
            warningDefaultSeconds: $defaults->warningDefaultSeconds,
        );
        self::assertSame($defaults->normalDefaultSeconds, $validated->normalDefaultSeconds);
    }

    public function testGlobalValidationRejectsMinBelowAllowedBound(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        IdleTimeoutPolicy::assertValidGlobalSettings(29, 1800, 900, 60, 30);
    }

    public function testGlobalValidationRejectsMinAboveMaxMinBound(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        IdleTimeoutPolicy::assertValidGlobalSettings(1801, 3600, 2000, 2000, 30);
    }

    public function testGlobalValidationRejectsMaxAboveAllowedBound(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        IdleTimeoutPolicy::assertValidGlobalSettings(30, 14401, 900, 60, 30);
    }

    public function testGlobalValidationRejectsMinGreaterThanMax(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        IdleTimeoutPolicy::assertValidGlobalSettings(300, 120, 200, 200, 30);
    }

    public function testGlobalValidationRejectsNormalDefaultOutsideBounds(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        IdleTimeoutPolicy::assertValidGlobalSettings(60, 600, 900, 60, 30);
    }

    public function testGlobalValidationRejectsKioskDefaultOutsideBounds(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        IdleTimeoutPolicy::assertValidGlobalSettings(60, 600, 300, 45, 30);
    }

    public function testGlobalValidationRejectsWarningOutsideRange(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        IdleTimeoutPolicy::assertValidGlobalSettings(30, 1800, 900, 60, 4);
    }

    public function testRuntimeClampingEnforcesTightenedSuperAdminBounds(): void
    {
        // Previously saved user timeout = 1200s, facility kiosk override = 300s
        // SuperAdmin later tightens bounds to [45, 180]
        $tightSettings = new IdleTimeoutSettingsDto(
            minSeconds: 45,
            maxSeconds: 180,
            normalDefaultSeconds: 120,
            kioskDefaultSeconds: 60,
            warningDefaultSeconds: 30,
        );

        self::assertSame(180, IdleTimeoutPolicy::resolveEffectiveNormalTimeout(1200, $tightSettings));
        self::assertSame(45, IdleTimeoutPolicy::resolveEffectiveNormalTimeout(30, $tightSettings));
        self::assertSame(120, IdleTimeoutPolicy::resolveEffectiveNormalTimeout(null, $tightSettings));

        self::assertSame(180, IdleTimeoutPolicy::resolveEffectiveKioskTimeout(300, $tightSettings));
        self::assertSame(45, IdleTimeoutPolicy::resolveEffectiveKioskTimeout(30, $tightSettings));
        self::assertSame(60, IdleTimeoutPolicy::resolveEffectiveKioskTimeout(null, $tightSettings));
    }

    public function testWarningLeadTimeClampsToAtMostHalfOfEffectiveTimeout(): void
    {
        $defaults = IdleTimeoutPolicy::defaultSettings();

        // 30s timeout with 30s warning -> clamped to 15s
        self::assertSame(15, IdleTimeoutPolicy::clampWarning(30, 30));
        self::assertSame(15, IdleTimeoutPolicy::resolveEffectiveWarning(30, 30, $defaults));

        // 60s timeout with 30s warning -> 30s
        self::assertSame(30, IdleTimeoutPolicy::clampWarning(30, 60));
        self::assertSame(30, IdleTimeoutPolicy::resolveEffectiveWarning(30, 60, $defaults));

        // 900s timeout with 30s warning -> 30s
        self::assertSame(30, IdleTimeoutPolicy::clampWarning(30, 900));
        self::assertSame(30, IdleTimeoutPolicy::resolveEffectiveWarning(30, 900, $defaults));

        // 30s timeout with 10s warning -> stays 10s
        self::assertSame(10, IdleTimeoutPolicy::clampWarning(10, 30));

        // 45s timeout with 30s warning -> intdiv(45, 2) = 22s
        self::assertSame(22, IdleTimeoutPolicy::clampWarning(30, 45));

        // Very large warning (300s) with 120s timeout -> 60s
        self::assertSame(60, IdleTimeoutPolicy::clampWarning(300, 120));
    }

    public function testUserPreferenceValidationAcceptsNullAndInBoundsAndRejectsOutOfBounds(): void
    {
        $settings = new IdleTimeoutSettingsDto(60, 600, 300, 60, 30);

        self::assertNull(IdleTimeoutPolicy::assertValidUserTimeoutPreference(null, $settings));
        self::assertSame(60, IdleTimeoutPolicy::assertValidUserTimeoutPreference(60, $settings));
        self::assertSame(600, IdleTimeoutPolicy::assertValidUserTimeoutPreference(600, $settings));

        self::assertNull(IdleTimeoutPolicy::assertValidUserWarningPreference(null));
        self::assertSame(5, IdleTimeoutPolicy::assertValidUserWarningPreference(5));
        self::assertSame(300, IdleTimeoutPolicy::assertValidUserWarningPreference(300));

        $this->expectException(\InvalidArgumentException::class);
        IdleTimeoutPolicy::assertValidUserTimeoutPreference(601, $settings);
    }

    public function testAnonymizeForRetentionResetsUserIdleTimeoutPreferences(): void
    {
        $user = new UserEntity(
            id: UserId::fromString('019b1000-0000-7000-8000-000000000101'),
            email: 'mitarbeiter-idle@example.test',
            displayName: 'Mitarbeiter Idle',
            passwordHash: 'hashed-password',
            role: UserRole::Mitarbeiter,
            facilityId: FacilityId::fromString('019b1000-0000-7000-8000-000000000102'),
        );
        $user->setIdleTimeoutPreferences(300, 45);
        self::assertSame(300, $user->getIdleTimeoutSeconds());
        self::assertSame(45, $user->getIdleWarningSeconds());

        $user->anonymizeForRetention(
            anonymizedEmail: 'anonym-019b@invalid.local',
            anonymizedDisplayName: 'Ehemalige Fachkraft',
            unusablePasswordHash: 'unusable-hash',
            now: new \DateTimeImmutable('2026-12-23 12:00:00', new \DateTimeZone('UTC')),
        );

        self::assertNull($user->getIdleTimeoutSeconds());
        self::assertNull($user->getIdleWarningSeconds());
    }
}
