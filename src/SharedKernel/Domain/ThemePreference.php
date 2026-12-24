<?php

declare(strict_types=1);

namespace App\SharedKernel\Domain;

enum ThemePreference: string
{
    public const string COOKIE_NAME = 'dp_theme';
    public const int COOKIE_MAX_AGE_SECONDS = 31_536_000;

    case System = 'system';
    case Light = 'light';
    case Dark = 'dark';

    public function label(): string
    {
        return match ($this) {
            self::System => 'System',
            self::Light => 'Hell',
            self::Dark => 'Dunkel',
        };
    }

    public function settingsLabel(): string
    {
        return match ($this) {
            self::System => 'System (geraeteabhaengig)',
            self::Light => 'Hell',
            self::Dark => 'Dunkel',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::System => 'Folgt automatisch der Hell-/Dunkel-Einstellung Ihres Betriebssystems oder Browsers.',
            self::Light => 'Zeigt die Anwendung dauerhaft im ruhigen hellen Design an.',
            self::Dark => 'Zeigt die Anwendung dauerhaft im augenschonenden dunklen Design an.',
        };
    }

    public function icon(): string
    {
        return match ($this) {
            self::System => 'monitor',
            self::Light => 'sun',
            self::Dark => 'moon',
        };
    }

    public static function fromNullableString(?string $value): self
    {
        return self::tryFromInput($value) ?? self::System;
    }

    public static function tryFromInput(?string $value): ?self
    {
        if ($value === null) {
            return null;
        }

        $trimmed = strtolower(trim($value));
        if ($trimmed === '') {
            return null;
        }

        return self::tryFrom($trimmed);
    }
}
