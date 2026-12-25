<?php

declare(strict_types=1);

namespace App\Support\Domain;

final readonly class SupportContextRouteSanitizer
{
    public const int MAX_LENGTH = 255;

    /**
     * Sanitizes a relative application route path by stripping query strings, fragments,
     * hosts/schemes, backslashes, and control characters.
     */
    public static function sanitize(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }

        // Reject control characters or whitespace inside paths
        if (preg_match('/[\x00-\x1F\x7F\s]/', $trimmed) === 1) {
            return null;
        }

        // Strip query string and fragment first so tokens/query params are never stored
        $queryPos = strpos($trimmed, '?');
        if ($queryPos !== false) {
            $trimmed = substr($trimmed, 0, $queryPos);
        }

        $fragmentPos = strpos($trimmed, '#');
        if ($fragmentPos !== false) {
            $trimmed = substr($trimmed, 0, $fragmentPos);
        }

        $trimmed = trim($trimmed);
        if ($trimmed === '') {
            return null;
        }

        // Must be a strictly relative internal path starting with a single '/'
        if (!str_starts_with($trimmed, '/') || str_starts_with($trimmed, '//')) {
            return null;
        }

        if (str_contains($trimmed, '\\') || str_contains($trimmed, '..')) {
            return null;
        }

        if (preg_match('/^[\/A-Za-z0-9._~:@!$&\'()*+,;=-]+$/', $trimmed) !== 1) {
            return null;
        }

        if (strlen($trimmed) > self::MAX_LENGTH) {
            $trimmed = substr($trimmed, 0, self::MAX_LENGTH);
        }

        if (self::isExcludedRoute($trimmed)) {
            return null;
        }

        return $trimmed;
    }

    public static function isExcludedRoute(string $path): bool
    {
        $normalized = strtolower($path);

        return $normalized === '/support'
            || str_starts_with($normalized, '/support/')
            || $normalized === '/admin/support'
            || str_starts_with($normalized, '/admin/support/')
            || $normalized === '/login'
            || str_starts_with($normalized, '/login/')
            || $normalized === '/kiosk'
            || str_starts_with($normalized, '/kiosk/');
    }
}
