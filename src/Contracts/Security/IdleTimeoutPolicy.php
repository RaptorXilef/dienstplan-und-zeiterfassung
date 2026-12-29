<?php

declare(strict_types=1);

namespace App\Contracts\Security;

final class IdleTimeoutPolicy
{
    public const int MIN_ALLOWED_BOUND = 30;
    public const int MAX_MIN_BOUND = 1800;
    public const int MAX_ALLOWED_BOUND = 14400;
    public const int WARNING_MIN_SECONDS = 5;
    public const int WARNING_MAX_SECONDS = 300;

    public const int DEFAULT_MIN_SECONDS = 30;
    public const int DEFAULT_MAX_SECONDS = 1800;
    public const int DEFAULT_NORMAL_TIMEOUT_SECONDS = 900;
    public const int DEFAULT_KIOSK_TIMEOUT_SECONDS = 60;
    public const int DEFAULT_WARNING_SECONDS = 30;

    public static function defaultSettings(): IdleTimeoutSettingsDto
    {
        return new IdleTimeoutSettingsDto(
            minSeconds: self::DEFAULT_MIN_SECONDS,
            maxSeconds: self::DEFAULT_MAX_SECONDS,
            normalDefaultSeconds: self::DEFAULT_NORMAL_TIMEOUT_SECONDS,
            kioskDefaultSeconds: self::DEFAULT_KIOSK_TIMEOUT_SECONDS,
            warningDefaultSeconds: self::DEFAULT_WARNING_SECONDS,
        );
    }

    public static function assertValidGlobalSettings(
        int $minSeconds,
        int $maxSeconds,
        int $normalDefaultSeconds,
        int $kioskDefaultSeconds,
        int $warningDefaultSeconds,
    ): IdleTimeoutSettingsDto {
        if ($minSeconds < self::MIN_ALLOWED_BOUND || $minSeconds > self::MAX_MIN_BOUND) {
            throw new \InvalidArgumentException(sprintf('Die Untergrenze fuer den Idle-Timeout muss zwischen %d und %d Sekunden liegen.', self::MIN_ALLOWED_BOUND, self::MAX_MIN_BOUND));
        }

        if ($maxSeconds < self::MIN_ALLOWED_BOUND || $maxSeconds > self::MAX_ALLOWED_BOUND) {
            throw new \InvalidArgumentException(sprintf('Die Obergrenze fuer den Idle-Timeout muss zwischen %d und %d Sekunden liegen.', self::MIN_ALLOWED_BOUND, self::MAX_ALLOWED_BOUND));
        }

        if ($minSeconds > $maxSeconds) {
            throw new \InvalidArgumentException('Die Untergrenze fuer den Idle-Timeout darf nicht groesser als die Obergrenze sein.');
        }

        if ($normalDefaultSeconds < $minSeconds || $normalDefaultSeconds > $maxSeconds) {
            throw new \InvalidArgumentException(sprintf('Der Standard-Timeout fuer normale Sitzungen muss innerhalb der erlaubten Grenzen (%d bis %d Sekunden) liegen.', $minSeconds, $maxSeconds));
        }

        if ($kioskDefaultSeconds < $minSeconds || $kioskDefaultSeconds > $maxSeconds) {
            throw new \InvalidArgumentException(sprintf('Der Standard-Timeout fuer Kiosk-Sitzungen muss innerhalb der erlaubten Grenzen (%d bis %d Sekunden) liegen.', $minSeconds, $maxSeconds));
        }

        if ($warningDefaultSeconds < self::WARNING_MIN_SECONDS || $warningDefaultSeconds > self::WARNING_MAX_SECONDS) {
            throw new \InvalidArgumentException(sprintf('Die Standard-Vorwarnzeit muss zwischen %d und %d Sekunden liegen.', self::WARNING_MIN_SECONDS, self::WARNING_MAX_SECONDS));
        }

        return new IdleTimeoutSettingsDto(
            minSeconds: $minSeconds,
            maxSeconds: $maxSeconds,
            normalDefaultSeconds: $normalDefaultSeconds,
            kioskDefaultSeconds: $kioskDefaultSeconds,
            warningDefaultSeconds: $warningDefaultSeconds,
        );
    }

    public static function assertValidUserTimeoutPreference(?int $timeoutSeconds, IdleTimeoutSettingsDto $settings): ?int
    {
        if ($timeoutSeconds === null) {
            return null;
        }

        if ($timeoutSeconds < $settings->minSeconds || $timeoutSeconds > $settings->maxSeconds) {
            throw new \InvalidArgumentException(sprintf('Der persoenliche Idle-Timeout muss zwischen %d und %d Sekunden liegen (Systemvorgabe).', $settings->minSeconds, $settings->maxSeconds));
        }

        return $timeoutSeconds;
    }

    public static function assertValidUserWarningPreference(?int $warningSeconds): ?int
    {
        if ($warningSeconds === null) {
            return null;
        }

        if ($warningSeconds < self::WARNING_MIN_SECONDS || $warningSeconds > self::WARNING_MAX_SECONDS) {
            throw new \InvalidArgumentException(sprintf('Die persoenliche Vorwarnzeit muss zwischen %d und %d Sekunden liegen.', self::WARNING_MIN_SECONDS, self::WARNING_MAX_SECONDS));
        }

        return $warningSeconds;
    }

    public static function assertValidFacilityKioskTimeoutOverride(?int $timeoutSeconds, IdleTimeoutSettingsDto $settings): ?int
    {
        if ($timeoutSeconds === null) {
            return null;
        }

        if ($timeoutSeconds < $settings->minSeconds || $timeoutSeconds > $settings->maxSeconds) {
            throw new \InvalidArgumentException(sprintf('Der einrichtungsspezifische Kiosk-Idle-Timeout muss zwischen %d und %d Sekunden liegen (Systemvorgabe).', $settings->minSeconds, $settings->maxSeconds));
        }

        return $timeoutSeconds;
    }

    public static function clampTimeout(int $value, int $min, int $max): int
    {
        if ($min > $max) {
            $max = $min;
        }

        return max($min, min($max, $value));
    }

    public static function clampWarning(int $warningSeconds, int $effectiveTimeoutSeconds): int
    {
        $boundedWarning = max(self::WARNING_MIN_SECONDS, min(self::WARNING_MAX_SECONDS, $warningSeconds));
        $maxWarningForTimeout = max(self::WARNING_MIN_SECONDS, intdiv($effectiveTimeoutSeconds, 2));

        return min($boundedWarning, $maxWarningForTimeout);
    }

    public static function resolveEffectiveNormalTimeout(?int $userTimeoutSeconds, IdleTimeoutSettingsDto $settings): int
    {
        return self::clampTimeout(
            $userTimeoutSeconds ?? $settings->normalDefaultSeconds,
            $settings->minSeconds,
            $settings->maxSeconds,
        );
    }

    public static function resolveEffectiveKioskTimeout(?int $facilityKioskOverrideSeconds, IdleTimeoutSettingsDto $settings): int
    {
        return self::clampTimeout(
            $facilityKioskOverrideSeconds ?? $settings->kioskDefaultSeconds,
            $settings->minSeconds,
            $settings->maxSeconds,
        );
    }

    public static function resolveDynamicWarningCap(int $effectiveTimeoutSeconds): int
    {
        $tierCap = match (true) {
            $effectiveTimeoutSeconds <= 90 => 10,
            $effectiveTimeoutSeconds <= 180 => 20,
            $effectiveTimeoutSeconds <= 600 => 30,
            default => 60,
        };

        $strictHalfCap = max(self::WARNING_MIN_SECONDS, intdiv($effectiveTimeoutSeconds - 1, 2));

        return min($tierCap, $strictHalfCap);
    }

    public static function resolveEffectiveWarning(
        ?int $userWarningSeconds,
        int $effectiveTimeoutSeconds,
        IdleTimeoutSettingsDto $settings,
        bool $isKiosk = false,
    ): int {
        $requestedWarning = $isKiosk
            ? $settings->warningDefaultSeconds
            : ($userWarningSeconds ?? $settings->warningDefaultSeconds);
        $dynamicCap = self::resolveDynamicWarningCap($effectiveTimeoutSeconds);

        return min(
            self::clampWarning($requestedWarning, $effectiveTimeoutSeconds),
            $dynamicCap,
        );
    }
}
