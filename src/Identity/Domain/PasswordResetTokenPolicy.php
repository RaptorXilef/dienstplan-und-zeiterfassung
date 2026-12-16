<?php

declare(strict_types=1);

namespace App\Identity\Domain;

final readonly class PasswordResetTokenPolicy
{
    public const int TOKEN_TTL_SECONDS = 3600;
    public const int RAW_TOKEN_BYTES = 32;
    public const int RAW_TOKEN_HEX_LENGTH = 64;
    public const int MIN_PASSWORD_LENGTH = 12;

    public function generateRawToken(): string
    {
        return bin2hex(random_bytes(self::RAW_TOKEN_BYTES));
    }

    public function hashToken(string $rawToken): string
    {
        return hash('sha256', trim($rawToken));
    }

    public function isValidRawTokenFormat(string $rawToken): bool
    {
        $trimmed = trim($rawToken);

        return strlen($trimmed) === self::RAW_TOKEN_HEX_LENGTH
            && preg_match('/^[0-9a-f]{64}$/', $trimmed) === 1;
    }

    public function calculateExpiresAt(\DateTimeImmutable $now): \DateTimeImmutable
    {
        return $now->modify(sprintf('+%d seconds', self::TOKEN_TTL_SECONDS));
    }

    public function isExpired(\DateTimeImmutable $expiresAt, \DateTimeImmutable $now): bool
    {
        return $now >= $expiresAt;
    }

    public function hashesMatch(string $expectedHash, string $candidateHash): bool
    {
        return hash_equals($expectedHash, $candidateHash);
    }
}
