<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity;

use App\Identity\Domain\Security\SecretCipherException;
use App\Identity\Infrastructure\Security\OpenSslSecretCipher;
use PHPUnit\Framework\TestCase;

final class OpenSslSecretCipherTest extends TestCase
{
    public function testEncryptDecryptRoundtripUsesUniqueIvEveryTime(): void
    {
        $cipher = new OpenSslSecretCipher('unit-test-app-secret-value');
        $plaintext = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

        $encryptedA = $cipher->encrypt($plaintext);
        $encryptedB = $cipher->encrypt($plaintext);

        self::assertNotSame($plaintext, $encryptedA);
        self::assertNotSame($encryptedA, $encryptedB);
        self::assertStringStartsWith('v1:', $encryptedA);
        self::assertSame($plaintext, $cipher->decrypt($encryptedA));
        self::assertSame($plaintext, $cipher->decrypt($encryptedB));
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
        $cipher->decrypt('v1:'.base64_encode($tampered));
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
        $cipher->decrypt('v1:'.base64_encode($tampered));
    }

    public function testDifferentAppSecretCannotDecrypt(): void
    {
        $cipherA = new OpenSslSecretCipher('secret-alpha');
        $cipherB = new OpenSslSecretCipher('secret-beta');

        $encrypted = $cipherA->encrypt('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ');

        $this->expectException(SecretCipherException::class);
        $cipherB->decrypt($encrypted);
    }
}
