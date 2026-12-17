<?php

declare(strict_types=1);

namespace App\Identity\Domain\SystemOperations;

final readonly class CronTokenPolicy
{
    public const int MIN_TOKEN_LENGTH = 32;

    public function isConfigured(string $configuredToken): bool
    {
        return strlen(trim($configuredToken)) >= self::MIN_TOKEN_LENGTH;
    }

    /**
     * Extracts a cron token ONLY from HTTP headers (Authorization: Bearer <token> or X-Cron-Token).
     * Query-string tokens are intentionally never accepted so secrets do not leak into access logs.
     */
    public function extractFromHeaders(?string $authorizationHeader, ?string $cronTokenHeader): ?string
    {
        if (is_string($cronTokenHeader)) {
            $trimmedCronHeader = trim($cronTokenHeader);
            if ($trimmedCronHeader !== '') {
                return $trimmedCronHeader;
            }
        }

        if (is_string($authorizationHeader) && preg_match('/^\s*Bearer\s+(.+)\s*$/i', $authorizationHeader, $matches) === 1) {
            $bearerToken = trim($matches[1]);
            if ($bearerToken !== '') {
                return $bearerToken;
            }
        }

        return null;
    }

    public function matches(string $configuredToken, ?string $submittedToken): bool
    {
        if (!$this->isConfigured($configuredToken)) {
            return false;
        }

        if ($submittedToken === null) {
            return false;
        }

        $normalizedSubmitted = trim($submittedToken);
        if ($normalizedSubmitted === '') {
            return false;
        }

        return hash_equals(trim($configuredToken), $normalizedSubmitted);
    }

    public function authorizeHeaders(
        string $configuredToken,
        ?string $authorizationHeader,
        ?string $cronTokenHeader,
    ): bool {
        $submittedToken = $this->extractFromHeaders($authorizationHeader, $cronTokenHeader);

        return $this->matches($configuredToken, $submittedToken);
    }
}
