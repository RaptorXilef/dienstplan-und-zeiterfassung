<?php

declare(strict_types=1);

namespace App\Identity\Application\SystemOperations;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class SetupTokenPolicy
{
    public const int MIN_PROD_TOKEN_LENGTH = 16;

    private string $normalizedToken;

    public function __construct(
        #[Autowire(param: 'kernel.environment')]
        private string $appEnv,
        #[Autowire('%env(default::APP_SETUP_TOKEN)%')]
        ?string $configuredToken = null,
    ) {
        $this->normalizedToken = $configuredToken !== null ? trim($configuredToken) : '';
    }

    public function isProduction(): bool
    {
        return $this->appEnv === 'prod';
    }

    public function hasConfiguredToken(): bool
    {
        return $this->normalizedToken !== '';
    }

    public function hasValidProdTokenConfiguration(): bool
    {
        return strlen($this->normalizedToken) >= self::MIN_PROD_TOKEN_LENGTH;
    }

    public function isTokenRequired(): bool
    {
        return $this->isProduction() || $this->hasConfiguredToken();
    }

    public function isSetupBlockedByMissingProdToken(): bool
    {
        return $this->isProduction() && !$this->hasValidProdTokenConfiguration();
    }

    public function verifySubmittedToken(?string $submittedToken): bool
    {
        if ($this->isSetupBlockedByMissingProdToken()) {
            return false;
        }

        if (!$this->isTokenRequired()) {
            return true;
        }

        if ($submittedToken === null) {
            return false;
        }

        $trimmed = trim($submittedToken);
        if ($trimmed === '') {
            return false;
        }

        return hash_equals($this->normalizedToken, $trimmed);
    }
}
