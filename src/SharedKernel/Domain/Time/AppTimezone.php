<?php

declare(strict_types=1);

namespace App\SharedKernel\Domain\Time;

final readonly class AppTimezone
{
    public const string DEFAULT_TIMEZONE = 'Europe/Berlin';

    public static function resolve(?string $configured): \DateTimeZone
    {
        return new \DateTimeZone(self::resolveName($configured));
    }

    public static function resolveName(?string $configured): string
    {
        $candidate = $configured !== null ? trim($configured) : '';
        if ($candidate !== '' && in_array($candidate, \DateTimeZone::listIdentifiers(), true)) {
            return $candidate;
        }

        return self::DEFAULT_TIMEZONE;
    }

    public static function default(): \DateTimeZone
    {
        return new \DateTimeZone(self::DEFAULT_TIMEZONE);
    }
}
