<?php

declare(strict_types=1);

namespace App\Identity\Domain\Security;

final readonly class DecryptedSecret
{
    public function __construct(
        public string $plaintext,
        public bool $needsReEncryption,
        public string $keySource,
    ) {
    }
}
