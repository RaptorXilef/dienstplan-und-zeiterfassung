<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity;

use App\Identity\Domain\Security\SecretCipherException;
use App\Identity\Infrastructure\Security\OpenSslSecretCipher;
use PHPUnit\Framework\TestCase;

final class OpenSslSecretCipherTest extends TestCase
{
    public function testEncryptDecryptRoundtripUsesV2TagAndUniqueIvEveryTime(): void
    {
        $cipher = new OpenSslSecretCipher('unit-test-app-secret-value', 'dedicated-encryption-key-alpha');
        $plaintext = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

        $encryptedA = $cipher->encrypt($plaintext);
        $encryptedB = $cipher->encrypt($plaintext);

        self::assertTrue($cipher->usesDedicatedEncryptionKey());
        self::assertNotSame($plaintext, $encryptedA);
        self::assertNotSame($encryptedA, $encryptedB);
        self::assertStringStartsWith('v2:', $encryptedA);

        $statusA = $cipher->decryptWithKeyStatus($encryptedA);
        self::assertSame($plaintext, $statusA->plaintext);
        self::assertFalse($statusA->needsReEncryption);
        self::assertSame('primary', $statusA->keySource);
        self::assertSame($plaintext, $cipher->decrypt($encryptedB));
    }

    public function testDecryptsLegacyV1AndUnprefixedPayloadsAndFlagsReEncryption(): void
    {
        $appSecret = 'legacy-app-secret-value';
        $plaintext = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';
        $legacyV1Key = hash_hkdf('sha256', $appSecret, 32, 'identity-totp-secret-v1');

        $iv = random_bytes(12);
        $tag = '';
        $rawCipher = openssl_encrypt($plaintext, 'aes-256-gcm', $legacyV1Key, OPENSSL_RAW_DATA, $iv, $tag, '', 16);
        self::assertIsString($rawCipher);

        $unprefixedPayload = base64_encode($iv.$tag.$rawCipher);
        $v1Payload = 'v1:'.$unprefixedPayload;

        // Even after introducing a dedicated APP_ENCRYPTION_KEY, legacy APP_SECRET payloads still decrypt seamlessly
        $cipherWithDedicatedKey = new OpenSslSecretCipher($appSecret, 'new-dedicated-key-2026');

        $v1Status = $cipherWithDedicatedKey->decryptWithKeyStatus($v1Payload);
        self::assertSame($plaintext, $v1Status->plaintext);
        self::assertTrue($v1Status->needsReEncryption);

        $unprefixedStatus = $cipherWithDedicatedKey->decryptWithKeyStatus($unprefixedPayload);
        self::assertSame($plaintext, $unprefixedStatus->plaintext);
        self::assertTrue($unprefixedStatus->needsReEncryption);
        self::assertSame('legacy_unprefixed', $unprefixedStatus->keySource);
    }

    public function testDecryptsViaPreviousKeyDuringRotationAndFlagsReEncryption(): void
    {
        $plaintext = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';
        $oldCipher = new OpenSslSecretCipher('app-secret', 'old-dedicated-key');
        $encryptedWithOldKey = $oldCipher->encrypt($plaintext);

        $rotatedCipher = new OpenSslSecretCipher('app-secret', 'new-dedicated-key', 'old-dedicated-key');
        $result = $rotatedCipher->decryptWithKeyStatus($encryptedWithOldKey);

        self::assertSame($plaintext, $result->plaintext);
        self::assertTrue($result->needsReEncryption);
        self::assertSame('previous', $result->keySource);

        $reEncrypted = $rotatedCipher->encrypt($result->plaintext);
        $afterRotation = $rotatedCipher->decryptWithKeyStatus($reEncrypted);
        self::assertSame($plaintext, $afterRotation->plaintext);
        self::assertFalse($afterRotation->needsReEncryption);
        self::assertSame('primary', $afterRotation->keySource);
    }

    public function testTamperedCiphertextIsRejected(): void
    {
        $cipher = new OpenSslSecretCipher('unit-test-app-secret-value');
        $encrypted = $cipher->encrypt('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ');

        $raw = base64_decode(substr($encrypted, 3), true);
        self::assertIsString($raw);

        // Flip last byte (ciphertext tamper)
        $tampered = $raw;
        $lastIdx = strlen($tampered) - 1;
        $tampered[$lastIdx] = chr(ord($tampered[$lastIdx]) ^ 0xFF);

        $this->expectException(SecretCipherException::class);
        $cipher->decrypt('v2:'.base64_encode($tampered));
    }

    public function testTamperedAuthenticationTagIsRejected(): void
    {
        $cipher = new OpenSslSecretCipher('unit-test-app-secret-value');
        $encrypted = $cipher->encrypt('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ');

        $raw = base64_decode(substr($encrypted, 3), true);
        self::assertIsString($raw);

        // Flip a byte inside the 16-byte tag (bytes 12..27)
        $tampered = $raw;
        $tampered[15] = chr(ord($tampered[15]) ^ 0x01);

        $this->expectException(SecretCipherException::class);
        $cipher->decrypt('v2:'.base64_encode($tampered));
    }

    public function testFailsWhenNeitherActiveNorPreviousKeyMatches(): void
    {
        $cipherA = new OpenSslSecretCipher('secret-alpha', 'key-alpha');
        $cipherB = new OpenSslSecretCipher('secret-beta', 'key-beta', 'key-gamma');

        $encrypted = $cipherA->encrypt('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ');

        $this->expectException(SecretCipherException::class);
        $cipherB->decrypt($encrypted);
    }
}
