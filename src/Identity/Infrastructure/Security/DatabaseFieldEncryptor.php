<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Security;

use App\Contracts\Security\DatabaseFieldEncryptorInterface;
use App\Contracts\Security\SecretEncryptionException;
use App\Contracts\Security\SecretEncryptorInterface;

final readonly class DatabaseFieldEncryptor implements DatabaseFieldEncryptorInterface
{
    private const string PREFIX_V2 = 'v2:';
    private const string PREFIX_V1 = 'v1:';
    private const int MIN_CIPHERTEXT_RAW_BYTES = 28; // 12-byte IV + 16-byte GCM auth tag

    public function __construct(
        private SecretEncryptorInterface $encryptor,
    ) {
    }

    public function encryptNullableString(?string $plaintext): ?string
    {
        if ($plaintext === null) {
            return null;
        }

        return $this->encryptString($plaintext);
    }

    public function decryptNullableString(?string $stored): ?string
    {
        if ($stored === null || $stored === '') {
            return $stored;
        }

        if ($this->isEncrypted($stored)) {
            return $this->encryptor->decrypt($stored);
        }

        return $stored;
    }

    public function encryptString(string $plaintext): string
    {
        if ($plaintext === '' || (str_starts_with($plaintext, self::PREFIX_V2) && $this->isEncrypted($plaintext))) {
            return $plaintext;
        }

        return $this->encryptor->encrypt($plaintext);
    }

    public function decryptString(string $stored): string
    {
        return $this->decryptNullableString($stored) ?? '';
    }

    public function encryptJsonPayload(array $data): string
    {
        $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        return $this->encryptor->encrypt($json);
    }

    public function encryptNullableJsonPayload(?array $data): ?string
    {
        if ($data === null) {
            return null;
        }

        return $this->encryptJsonPayload($data);
    }

    public function decryptJsonPayload(string $stored): array
    {
        if ($stored === '') {
            return [];
        }

        $json = $this->isEncrypted($stored)
            ? $this->encryptor->decrypt($stored)
            : $stored;

        try {
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new SecretEncryptionException('Entschluesselter JSON-Wert konnte nicht geparst werden: '.$exception->getMessage(), 0, $exception);
        }

        if (!is_array($decoded)) {
            throw new SecretEncryptionException('Entschluesselter JSON-Wert ist kein gueltiges Array.');
        }

        return $decoded;
    }

    public function decryptNullableJsonPayload(?string $stored): ?array
    {
        if ($stored === null || $stored === '') {
            return null;
        }

        return $this->decryptJsonPayload($stored);
    }

    public function isEncrypted(?string $stored): bool
    {
        if ($stored === null || $stored === '') {
            return false;
        }

        if (str_starts_with($stored, self::PREFIX_V2)) {
            $payload = substr($stored, strlen(self::PREFIX_V2));
        } elseif (str_starts_with($stored, self::PREFIX_V1)) {
            $payload = substr($stored, strlen(self::PREFIX_V1));
        } else {
            return false;
        }

        if ($payload === '') {
            return false;
        }

        $decoded = base64_decode($payload, true);

        return $decoded !== false && strlen($decoded) >= self::MIN_CIPHERTEXT_RAW_BYTES;
    }

    public function isLegacyPlaintext(?string $stored): bool
    {
        return $stored !== null && $stored !== '' && !$this->isEncrypted($stored);
    }

    public function needsEncryptionOrRotation(?string $stored, ?SecretEncryptorInterface $encryptor = null): bool
    {
        if ($stored === null || $stored === '') {
            return false;
        }

        if (!$this->isEncrypted($stored)) {
            return true;
        }

        $activeEncryptor = $encryptor ?? $this->encryptor;

        return $activeEncryptor->needsReEncryption($stored);
    }

    public function rotateStoredValue(string $stored, SecretEncryptorInterface $encryptor): string
    {
        if ($this->isEncrypted($stored)) {
            $plaintext = $encryptor->decrypt($stored);

            return $encryptor->encrypt($plaintext);
        }

        return $encryptor->encrypt($stored);
    }
}
