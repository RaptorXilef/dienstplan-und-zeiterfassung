<?php

declare(strict_types=1);

namespace App\Identity\Domain\Security;

enum TotpAlgorithm: string
{
    case Sha1 = 'sha1';
    case Sha256 = 'sha256';
    case Sha512 = 'sha512';

    public function otpAuthLabel(): string
    {
        return match ($this) {
            self::Sha1 => 'SHA1',
            self::Sha256 => 'SHA256',
            self::Sha512 => 'SHA512',
        };
    }

    public function displayLabel(): string
    {
        return match ($this) {
            self::Sha1 => 'SHA-1',
            self::Sha256 => 'SHA-256',
            self::Sha512 => 'SHA-512',
        };
    }
}
