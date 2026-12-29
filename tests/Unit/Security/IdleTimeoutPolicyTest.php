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

    public function testWarningLeadTimeClampsToAtMostHalfOfEffectiveTimeoutAndDynamicTiers(): void
    {
        $defaults = IdleTimeoutPolicy::defaultSettings();

        // clampWarning() preserves direct half-timeout clamping semantics
        self::assertSame(15, IdleTimeoutPolicy::clampWarning(30, 30));
        self::assertSame(30, IdleTimeoutPolicy::clampWarning(30, 60));
        self::assertSame(30, IdleTimeoutPolicy::clampWarning(30, 900));
        self::assertSame(10, IdleTimeoutPolicy::clampWarning(10, 30));
        self::assertSame(22, IdleTimeoutPolicy::clampWarning(30, 45));
        self::assertSame(60, IdleTimeoutPolicy::clampWarning(300, 120));

        // resolveDynamicWarningCap() exact boundary table (kills all <= / -1 / min / max mutants)
        self::assertSame(5, IdleTimeoutPolicy::resolveDynamicWarningCap(10));
        self::assertSame(5, IdleTimeoutPolicy::resolveDynamicWarningCap(11));
        self::assertSame(5, IdleTimeoutPolicy::resolveDynamicWarningCap(12));
        self::assertSame(6, IdleTimeoutPolicy::resolveDynamicWarningCap(13));
        self::assertSame(7, IdleTimeoutPolicy::resolveDynamicWarningCap(15));
        self::assertSame(9, IdleTimeoutPolicy::resolveDynamicWarningCap(20));
        self::assertSame(10, IdleTimeoutPolicy::resolveDynamicWarningCap(21));
        self::assertSame(10, IdleTimeoutPolicy::resolveDynamicWarningCap(30));
        self::assertSame(10, IdleTimeoutPolicy::resolveDynamicWarningCap(45));
        self::assertSame(10, IdleTimeoutPolicy::resolveDynamicWarningCap(60));
        self::assertSame(10, IdleTimeoutPolicy::resolveDynamicWarningCap(90));
        self::assertSame(20, IdleTimeoutPolicy::resolveDynamicWarningCap(91));
        self::assertSame(20, IdleTimeoutPolicy::resolveDynamicWarningCap(120));
        self::assertSame(20, IdleTimeoutPolicy::resolveDynamicWarningCap(180));
        self::assertSame(30, IdleTimeoutPolicy::resolveDynamicWarningCap(181));
        self::assertSame(30, IdleTimeoutPolicy::resolveDynamicWarningCap(300));
        self::assertSame(30, IdleTimeoutPolicy::resolveDynamicWarningCap(600));
        self::assertSame(60, IdleTimeoutPolicy::resolveDynamicWarningCap(601));
        self::assertSame(60, IdleTimeoutPolicy::resolveDynamicWarningCap(900));

        // resolveEffectiveWarning() applies dynamic cap cleanly (60s kiosk timeout -> 10s warning!)
        self::assertSame(10, IdleTimeoutPolicy::resolveEffectiveWarning(30, 30, $defaults));
        self::assertSame(10, IdleTimeoutPolicy::resolveEffectiveWarning(30, 60, $defaults));
        self::assertSame(10, IdleTimeoutPolicy::resolveEffectiveWarning(null, 60, $defaults, isKiosk: true));
        self::assertSame(10, IdleTimeoutPolicy::resolveEffectiveWarning(60, 60, $defaults, isKiosk: true));
        self::assertSame(20, IdleTimeoutPolicy::resolveEffectiveWarning(30, 120, $defaults));
        self::assertSame(30, IdleTimeoutPolicy::resolveEffectiveWarning(30, 300, $defaults));
        self::assertSame(30, IdleTimeoutPolicy::resolveEffectiveWarning(30, 900, $defaults));
        self::assertSame(45, IdleTimeoutPolicy::resolveEffectiveWarning(45, 900, $defaults));
        self::assertSame(60, IdleTimeoutPolicy::resolveEffectiveWarning(120, 900, $defaults));

        // Shared kiosk ignores personal desktop warning preferences (both smaller and larger)
        self::assertSame(10, IdleTimeoutPolicy::resolveEffectiveWarning(5, 60, $defaults, isKiosk: true));
        self::assertSame(5, IdleTimeoutPolicy::resolveEffectiveWarning(5, 60, $defaults, isKiosk: false));
        self::assertSame(30, IdleTimeoutPolicy::resolveEffectiveWarning(60, 900, $defaults, isKiosk: true));
        self::assertSame(60, IdleTimeoutPolicy::resolveEffectiveWarning(60, 900, $defaults, isKiosk: false));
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
