<?php

declare(strict_types=1);

namespace App\Contracts\Security;

interface SecretEncryptorInterface
{
    public function encrypt(string $plaintext): string;

    public function decrypt(string $ciphertext): string;

    public function needsReEncryption(string $ciphertext): bool;

    public function withPreviousKey(string $previousKey): self;
}
