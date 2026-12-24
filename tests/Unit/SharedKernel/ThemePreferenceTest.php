<?php

declare(strict_types=1);

namespace App\Tests\Unit\SharedKernel;

use App\Contracts\Security\UserRole;
use App\Identity\Infrastructure\Persistence\Entity\UserEntity;
use App\SharedKernel\Domain\ThemePreference;
use App\SharedKernel\Domain\UserId;
use PHPUnit\Framework\TestCase;

final class ThemePreferenceTest extends TestCase
{
    public function testStrictWhitelistParsingAndSafeFallback(): void
    {
        self::assertSame(ThemePreference::System, ThemePreference::fromNullableString(null));
        self::assertSame(ThemePreference::System, ThemePreference::fromNullableString(''));
        self::assertSame(ThemePreference::System, ThemePreference::fromNullableString('   '));
        self::assertSame(ThemePreference::System, ThemePreference::fromNullableString('system'));
        self::assertSame(ThemePreference::Light, ThemePreference::fromNullableString('light'));
        self::assertSame(ThemePreference::Dark, ThemePreference::fromNullableString('dark'));
        self::assertSame(ThemePreference::Dark, ThemePreference::fromNullableString('  DARK  '));
        self::assertSame(ThemePreference::System, ThemePreference::fromNullableString('midnight'));
        self::assertSame(ThemePreference::System, ThemePreference::fromNullableString('<script>alert(1)</script>'));

        self::assertNull(ThemePreference::tryFromInput(null));
        self::assertNull(ThemePreference::tryFromInput(''));
        self::assertNull(ThemePreference::tryFromInput('neon'));
        self::assertSame(ThemePreference::Light, ThemePreference::tryFromInput('Light'));
        self::assertSame(ThemePreference::Dark, ThemePreference::tryFromInput('dark'));
    }

    public function testLabelsDescriptionsAndIconsAreDefinedForAllCases(): void
    {
        self::assertSame('System', ThemePreference::System->label());
        self::assertSame('System (geraeteabhaengig)', ThemePreference::System->settingsLabel());
        self::assertSame('monitor', ThemePreference::System->icon());
        self::assertNotSame('', ThemePreference::System->description());

        self::assertSame('Hell', ThemePreference::Light->label());
        self::assertSame('Hell', ThemePreference::Light->settingsLabel());
        self::assertSame('sun', ThemePreference::Light->icon());
        self::assertNotSame('', ThemePreference::Light->description());

        self::assertSame('Dunkel', ThemePreference::Dark->label());
        self::assertSame('Dunkel', ThemePreference::Dark->settingsLabel());
        self::assertSame('moon', ThemePreference::Dark->icon());
        self::assertNotSame('', ThemePreference::Dark->description());
    }

    public function testUserEntityDefaultsToSystemAndResetsOnAnonymization(): void
    {
        $user = new UserEntity(
            id: UserId::fromString('0194a3b2-c4d5-7e8f-9a0b-00000017e001'),
            email: 'theme-unit@example.test',
            displayName: 'Theme Unit',
            passwordHash: 'hashed-password',
            role: UserRole::Admin,
        );

        self::assertSame(ThemePreference::System, $user->getThemePreference());

        $user->setThemePreference(ThemePreference::Dark);
        self::assertSame(ThemePreference::Dark, $user->getThemePreference());

        $user->anonymizeForRetention(
            anonymizedEmail: 'anon-17e@anonymized.invalid',
            anonymizedDisplayName: 'Geloeschtes Konto',
            unusablePasswordHash: 'unusable-hash',
            now: new \DateTimeImmutable('2026-12-25 10:00:00', new \DateTimeZone('UTC')),
        );

        self::assertSame(ThemePreference::System, $user->getThemePreference());
    }
}
