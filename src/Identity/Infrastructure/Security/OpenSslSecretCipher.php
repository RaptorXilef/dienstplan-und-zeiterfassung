<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Security;

use App\Contracts\Security\SecretEncryptorInterface;
use App\Identity\Application\Port\SecretCipherInterface;
use App\Identity\Domain\Security\DecryptedSecret;
use App\Identity\Domain\Security\SecretCipherException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class OpenSslSecretCipher implements SecretCipherInterface, SecretEncryptorInterface
{
    private const string CIPHER = 'aes-256-gcm';
    private const string VERSION_V1_PREFIX = 'v1:';
    private const string VERSION_V2_PREFIX = 'v2:';
    private const string HKDF_INFO_V1 = 'identity-totp-secret-v1';
    private const string HKDF_INFO_V2 = 'identity-totp-secret-v2';
    private const int IV_LENGTH = 12;
    private const int TAG_LENGTH = 16;

    private string $appSecret;
    private ?string $encryptionKey;
    private bool $usesDedicatedKey;
    private string $primaryKeyV2;
    private string $primaryKeyV1;

    /**
     * @var list<string>
     */
    private array $fallbackRawKeys;

    public function __construct(
        #[Autowire(param: 'kernel.secret')]
        string $appSecret,
        #[Autowire('%env(default::APP_ENCRYPTION_KEY)%')]
        ?string $encryptionKey = null,
        #[Autowire('%env(default::APP_ENCRYPTION_KEY_PREVIOUS)%')]
        ?string $previousEncryptionKey = null,
    ) {
        $this->appSecret = $appSecret;
        $trimmedEncryptionKey = $encryptionKey !== null ? trim($encryptionKey) : '';
        $this->encryptionKey = $trimmedEncryptionKey !== '' ? $trimmedEncryptionKey : null;
        $this->usesDedicatedKey = $this->encryptionKey !== null;

        $activeRawKey = $this->encryptionKey ?? $appSecret;
        if ($activeRawKey === '') {
            throw new SecretCipherException('Encryption key or application secret must not be empty for MFA secret encryption.');
        }

        $this->primaryKeyV2 = hash_hkdf('sha256', $activeRawKey, 32, self::HKDF_INFO_V2);
        $this->primaryKeyV1 = hash_hkdf('sha256', $activeRawKey, 32, self::HKDF_INFO_V1);

        $fallbacks = [];
        $trimmedPrevious = $previousEncryptionKey !== null ? trim($previousEncryptionKey) : '';
        if ($trimmedPrevious !== '' && $trimmedPrevious !== $activeRawKey) {
            $fallbacks[] = $trimmedPrevious;
        }

        // Seamless migration fallback from APP_SECRET when switching to a dedicated APP_ENCRYPTION_KEY
        if ($this->usesDedicatedKey && $appSecret !== '' && $appSecret !== $activeRawKey && !in_array($appSecret, $fallbacks, true)) {
            $fallbacks[] = $appSecret;
        }

        $this->fallbackRawKeys = $fallbacks;
    }

    public function usesDedicatedEncryptionKey(): bool
    {
        return $this->usesDedicatedKey;
    }

    public function withPreviousKey(string $previousKey): self
    {
        return new self($this->appSecret, $this->encryptionKey, $previousKey);
    }

    public function encrypt(string $plaintext): string
    {
        $iv = random_bytes(self::IV_LENGTH);
        $tag = '';

        $encrypted = openssl_encrypt(
            $plaintext,
            self::CIPHER,
            $this->primaryKeyV2,
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            '',
            self::TAG_LENGTH,
        );

        if ($encrypted === false || strlen($tag) !== self::TAG_LENGTH) {
            throw new SecretCipherException('Failed to encrypt secret with AES-256-GCM.');
        }

        return self::VERSION_V2_PREFIX.base64_encode($iv.$tag.$encrypted);
    }

    public function decrypt(string $ciphertext): string
    {
        return $this->decryptWithKeyStatus($ciphertext)->plaintext;
    }

    public function needsReEncryption(string $ciphertext): bool
    {
        return $this->decryptWithKeyStatus($ciphertext)->needsReEncryption;
    }

    public function decryptWithKeyStatus(string $ciphertext): DecryptedSecret
    {
        if ($ciphertext === '') {
            throw new SecretCipherException('Encrypted secret must not be empty.');
        }

        if (str_starts_with($ciphertext, self::VERSION_V2_PREFIX)) {
            $raw = $this->decodePayload(substr($ciphertext, strlen(self::VERSION_V2_PREFIX)));

            $primaryPlaintext = $this->tryDecryptRaw($raw, $this->primaryKeyV2);
            if ($primaryPlaintext !== null) {
                return new DecryptedSecret($primaryPlaintext, needsReEncryption: false, keySource: 'primary');
            }

            foreach ($this->fallbackRawKeys as $fallbackRawKey) {
                $fallbackKeyV2 = hash_hkdf('sha256', $fallbackRawKey, 32, self::HKDF_INFO_V2);
                $fallbackPlaintext = $this->tryDecryptRaw($raw, $fallbackKeyV2);
                if ($fallbackPlaintext !== null) {
                    return new DecryptedSecret($fallbackPlaintext, needsReEncryption: true, keySource: 'previous');
                }
            }

            throw new SecretCipherException('Failed to authenticate or decrypt secret.');
        }

        if (str_starts_with($ciphertext, self::VERSION_V1_PREFIX)) {
            $raw = $this->decodePayload(substr($ciphertext, strlen(self::VERSION_V1_PREFIX)));

            $primaryPlaintext = $this->tryDecryptRaw($raw, $this->primaryKeyV1);
            if ($primaryPlaintext !== null) {
                return new DecryptedSecret($primaryPlaintext, needsReEncryption: true, keySource: 'legacy_v1');
            }

            foreach ($this->fallbackRawKeys as $fallbackRawKey) {
                $fallbackKeyV1 = hash_hkdf('sha256', $fallbackRawKey, 32, self::HKDF_INFO_V1);
                $fallbackPlaintext = $this->tryDecryptRaw($raw, $fallbackKeyV1);
                if ($fallbackPlaintext !== null) {
                    return new DecryptedSecret($fallbackPlaintext, needsReEncryption: true, keySource: 'previous_v1');
                }
            }

            throw new SecretCipherException('Failed to authenticate or decrypt secret.');
        }

        // Unknown explicit version tag (e.g. "v99:...") must be rejected
        if (str_contains($ciphertext, ':')) {
            throw new SecretCipherException('Unsupported encrypted secret format.');
        }

        // Legacy unprefixed base64 payload (AES-256-GCM iv || tag || ciphertext)
        $raw = $this->decodePayload($ciphertext);

        $candidateKeys = [
            $this->primaryKeyV1,
            $this->primaryKeyV2,
        ];
        foreach ($this->fallbackRawKeys as $fallbackRawKey) {
            $candidateKeys[] = hash_hkdf('sha256', $fallbackRawKey, 32, self::HKDF_INFO_V1);
            $candidateKeys[] = hash_hkdf('sha256', $fallbackRawKey, 32, self::HKDF_INFO_V2);
        }

        foreach ($candidateKeys as $candidateKey) {
            $plaintext = $this->tryDecryptRaw($raw, $candidateKey);
            if ($plaintext !== null) {
                return new DecryptedSecret($plaintext, needsReEncryption: true, keySource: 'legacy_unprefixed');
            }
        }

        throw new SecretCipherException('Failed to authenticate or decrypt secret.');
    }

    private function decodePayload(string $base64Payload): string
    {
        $raw = base64_decode($base64Payload, true);
        if ($raw === false || strlen($raw) < self::IV_LENGTH + self::TAG_LENGTH) {
            throw new SecretCipherException('Corrupted encrypted secret payload.');
        }

        return $raw;
    }

    private function tryDecryptRaw(string $raw, string $derivedKey): ?string
    {
        $iv = substr($raw, 0, self::IV_LENGTH);
        $tag = substr($raw, self::IV_LENGTH, self::TAG_LENGTH);
        $data = substr($raw, self::IV_LENGTH + self::TAG_LENGTH);

        $decrypted = openssl_decrypt(
            $data,
            self::CIPHER,
            $derivedKey,
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
        );

        return is_string($decrypted) ? $decrypted : null;
    }
}
