<?php

declare(strict_types=1);

namespace App\Identity\Domain\SystemOperations;

final readonly class DeployTokenPolicy
{
    public const int MIN_PROD_TOKEN_LENGTH = 32;
    public const int MIN_NON_PROD_TOKEN_LENGTH = 16;

    public function isEnabled(string $configuredToken, string $appEnv): bool
    {
        $normalizedToken = trim($configuredToken);
        if ($normalizedToken === '') {
            return false;
        }

        $minLength = $appEnv === 'prod'
            ? self::MIN_PROD_TOKEN_LENGTH
            : self::MIN_NON_PROD_TOKEN_LENGTH;

        return strlen($normalizedToken) >= $minLength;
    }

    public function matches(string $configuredToken, string $submittedToken, string $appEnv): bool
    {
        if (!$this->isEnabled($configuredToken, $appEnv)) {
            return false;
        }

        if ($submittedToken === '') {
            return false;
        }

        return hash_equals(trim($configuredToken), $submittedToken);
    }
}
