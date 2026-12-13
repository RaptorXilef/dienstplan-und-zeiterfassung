<?php

declare(strict_types=1);

namespace App\Identity\Application\Port;

interface SecretCipherInterface
{
    public function encrypt(string $plaintext): string;

    public function decrypt(string $ciphertext): string;
}
