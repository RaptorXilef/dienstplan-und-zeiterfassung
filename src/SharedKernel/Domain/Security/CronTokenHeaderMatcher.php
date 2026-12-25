<?php

declare(strict_types=1);

namespace App\SharedKernel\Domain\Security;

final readonly class CronTokenHeaderMatcher
{
    public const int MIN_TOKEN_LENGTH = 32;

    public function isConfigured(string $configuredToken): bool
    {
        return strlen(trim($configuredToken)) >= self::MIN_TOKEN_LENGTH;
    }

    /**
     * Extracts a cron token ONLY from HTTP headers (custom headers first, then Authorization: Bearer).
     * Query-string tokens are intentionally never accepted so secrets do not leak into access logs.
     */
    public function extractFromHeaders(?string $authorizationHeader, ?string ...$tokenHeaders): ?string
    {
        foreach ($tokenHeaders as $headerValue) {
            if (is_string($headerValue)) {
                $trimmed = trim($headerValue);
                if ($trimmed !== '') {
                    return $trimmed;
                }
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
        if (!$this->isConfigured($configuredToken) || $submittedToken === null) {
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
        ?string ...$tokenHeaders,
    ): bool {
        $submittedToken = $this->extractFromHeaders($authorizationHeader, ...$tokenHeaders);

        return $this->matches($configuredToken, $submittedToken);
    }
}
