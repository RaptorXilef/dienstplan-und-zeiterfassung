<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Security;

use App\Identity\Application\Port\SecretCipherInterface;
use App\Identity\Domain\Security\SecretCipherException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class OpenSslSecretCipher implements SecretCipherInterface
{
    private const string CIPHER = 'aes-256-gcm';
    private const string VERSION_PREFIX = 'v1:';
    private const string HKDF_INFO = 'identity-totp-secret-v1';
    private const int IV_LENGTH = 12;
    private const int TAG_LENGTH = 16;

    private string $key;

    public function __construct(
        #[Autowire('%kernel.secret%')]
        string $appSecret,
    ) {
        if ($appSecret === '') {
            throw new SecretCipherException('Application secret must not be empty for MFA secret encryption.');
        }

        $this->key = hash_hkdf('sha256', $appSecret, 32, self::HKDF_INFO);
    }

    public function encrypt(string $plaintext): string
    {
        $iv = random_bytes(self::IV_LENGTH);
        $tag = '';

        $encrypted = openssl_encrypt(
            $plaintext,
            self::CIPHER,
            $this->key,
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            '',
            self::TAG_LENGTH,
        );

        if ($encrypted === false || strlen($tag) !== self::TAG_LENGTH) {
            throw new SecretCipherException('Failed to encrypt secret with AES-256-GCM.');
        }

        return self::VERSION_PREFIX.base64_encode($iv.$tag.$encrypted);
    }

    public function decrypt(string $ciphertext): string
    {
        if (!str_starts_with($ciphertext, self::VERSION_PREFIX)) {
            throw new SecretCipherException('Unsupported encrypted secret format.');
        }

        $payload = substr($ciphertext, strlen(self::VERSION_PREFIX));
        $raw = base64_decode($payload, true);
        if ($raw === false || strlen($raw) < self::IV_LENGTH + self::TAG_LENGTH) {
            throw new SecretCipherException('Corrupted encrypted secret payload.');
        }

        $iv = substr($raw, 0, self::IV_LENGTH);
        $tag = substr($raw, self::IV_LENGTH, self::TAG_LENGTH);
        $data = substr($raw, self::IV_LENGTH + self::TAG_LENGTH);

        $decrypted = openssl_decrypt(
            $data,
            self::CIPHER,
            $this->key,
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
        );

        if ($decrypted === false) {
            throw new SecretCipherException('Failed to authenticate or decrypt secret.');
        }

        return $decrypted;
    }
}
