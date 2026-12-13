<?php

declare(strict_types=1);

namespace App\Identity\Application\Port;

use App\Identity\Domain\Security\DecryptedSecret;

interface SecretCipherInterface
{
    public function encrypt(string $plaintext): string;

    public function decrypt(string $ciphertext): string;

    public function decryptWithKeyStatus(string $ciphertext): DecryptedSecret;

    public function withPreviousKey(string $previousKey): self;

    public function usesDedicatedEncryptionKey(): bool;
}
