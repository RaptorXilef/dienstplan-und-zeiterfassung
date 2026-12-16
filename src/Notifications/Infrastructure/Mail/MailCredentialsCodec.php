<?php

declare(strict_types=1);

namespace App\Notifications\Infrastructure\Mail;

use App\Contracts\Security\SecretEncryptorInterface;
use App\Notifications\Domain\Mail\MailSecretCredentials;

final readonly class MailCredentialsCodec
{
    public function __construct(
        private SecretEncryptorInterface $encryptor,
    ) {
    }

    public function encrypt(MailSecretCredentials $credentials): ?string
    {
        if ($credentials->isEmpty()) {
            return null;
        }

        $encoded = json_encode($credentials->toArray(), JSON_THROW_ON_ERROR);

        return $this->encryptor->encrypt($encoded);
    }

    public function decrypt(?string $encryptedJson): MailSecretCredentials
    {
        if ($encryptedJson === null || trim($encryptedJson) === '') {
            return MailSecretCredentials::empty();
        }

        $decrypted = $this->encryptor->decrypt($encryptedJson);

        $decoded = json_decode($decrypted, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            return MailSecretCredentials::empty();
        }

        /* @var array<string, mixed> $decoded */
        return MailSecretCredentials::fromArray($decoded);
    }
}
