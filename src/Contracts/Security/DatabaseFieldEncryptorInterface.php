<?php

declare(strict_types=1);

namespace App\Contracts\Security;

/**
 * Public cross-slice security contract for field-level database encryption and rotation.
 *
 * @api
 */
interface DatabaseFieldEncryptorInterface
{
    public function encryptNullableString(?string $plaintext): ?string;

    public function decryptNullableString(?string $stored): ?string;

    public function encryptString(string $plaintext): string;

    public function decryptString(string $stored): string;

    /**
     * @param array<int|string, mixed> $data
     */
    public function encryptJsonPayload(array $data): string;

    /**
     * @param array<int|string, mixed>|null $data
     */
    public function encryptNullableJsonPayload(?array $data): ?string;

    /**
     * @return array<int|string, mixed>
     */
    public function decryptJsonPayload(string $stored): array;

    /**
     * @return array<int|string, mixed>|null
     */
    public function decryptNullableJsonPayload(?string $stored): ?array;

    public function isEncrypted(?string $stored): bool;

    public function isLegacyPlaintext(?string $stored): bool;

    public function needsEncryptionOrRotation(?string $stored, ?SecretEncryptorInterface $encryptor = null): bool;

    public function rotateStoredValue(string $stored, SecretEncryptorInterface $encryptor): string;
}
