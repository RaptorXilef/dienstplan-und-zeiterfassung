<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity;

use App\Contracts\Security\SecretEncryptionException;
use App\Identity\Infrastructure\Security\DatabaseFieldEncryptor;
use App\Identity\Infrastructure\Security\OpenSslSecretCipher;
use PHPUnit\Framework\TestCase;

final class DatabaseFieldEncryptorTest extends TestCase
{
    public function testEncryptAndDecryptStringRoundtripUsesV2AndHidesPlaintext(): void
    {
        $cipher = new OpenSslSecretCipher('app-secret-2026', 'dedicated-key-2026-abcdef');
        $encryptor = new DatabaseFieldEncryptor($cipher);

        $plaintext = 'Krankmeldung: 1992-05-14 - Private Notiz mit Umlauten aeoeue';
        $ciphertext = $encryptor->encryptNullableString($plaintext);

        self::assertNotNull($ciphertext);
        self::assertStringStartsWith('v2:', $ciphertext);
        self::assertStringNotContainsString('Krank', $ciphertext);
        self::assertStringNotContainsString('1992-05-14', $ciphertext);
        self::assertStringNotContainsString('Private Notiz', $ciphertext);
        self::assertTrue($encryptor->isEncrypted($ciphertext));
        self::assertFalse($encryptor->isLegacyPlaintext($ciphertext));
        self::assertFalse($encryptor->needsEncryptionOrRotation($ciphertext));

        self::assertSame($plaintext, $encryptor->decryptNullableString($ciphertext));
        self::assertSame($plaintext, $encryptor->decryptString($ciphertext));

        // Never double-encrypt an already v2:-encrypted value
        self::assertSame($ciphertext, $encryptor->encryptNullableString($ciphertext));
        self::assertSame($ciphertext, $encryptor->encryptString($ciphertext));
    }

    public function testNullAndEmptyStringsAreHandledCleanly(): void
    {
        $cipher = new OpenSslSecretCipher('app-secret-2026', 'dedicated-key-2026-abcdef');
        $encryptor = new DatabaseFieldEncryptor($cipher);

        self::assertNull($encryptor->encryptNullableString(null));
        self::assertNull($encryptor->decryptNullableString(null));
        self::assertSame('', $encryptor->encryptNullableString(''));
        self::assertSame('', $encryptor->decryptNullableString(''));
        self::assertSame('', $encryptor->encryptString(''));
        self::assertSame('', $encryptor->decryptString(''));
        self::assertNull($encryptor->encryptNullableJsonPayload(null));
        self::assertNull($encryptor->decryptNullableJsonPayload(null));
        self::assertNull($encryptor->decryptNullableJsonPayload(''));
        self::assertSame([], $encryptor->decryptJsonPayload(''));

        self::assertFalse($encryptor->isEncrypted(null));
        self::assertFalse($encryptor->isEncrypted(''));
        self::assertFalse($encryptor->isLegacyPlaintext(null));
        self::assertFalse($encryptor->isLegacyPlaintext(''));
        self::assertFalse($encryptor->needsEncryptionOrRotation(null));
        self::assertFalse($encryptor->needsEncryptionOrRotation(''));
    }

    public function testEncryptAndDecryptJsonPayloadRoundtripAndLegacyPlaintextJson(): void
    {
        $cipher = new OpenSslSecretCipher('app-secret-2026', 'dedicated-key-2026-abcdef');
        $encryptor = new DatabaseFieldEncryptor($cipher);

        $payload = [
            1 => ['dayNote' => 'K', 'employeeTimesheetNote' => 'Arzttermin 1992-05-14'],
            2 => ['dayNote' => 'KK', 'timesheetRemarkOverride' => 'Kind krank'],
        ];

        $ciphertext = $encryptor->encryptJsonPayload($payload);
        self::assertStringStartsWith('v2:', $ciphertext);
        self::assertStringNotContainsString('Arzttermin', $ciphertext);
        self::assertStringNotContainsString('Kind krank', $ciphertext);
        self::assertSame($payload, $encryptor->decryptJsonPayload($ciphertext));

        // Transparent legacy plaintext JSON compatibility
        $legacyJsonObject = '{"1":"Betriebsausflug Kita","2":"Feiertag"}';
        self::assertFalse($encryptor->isEncrypted($legacyJsonObject));
        self::assertTrue($encryptor->isLegacyPlaintext($legacyJsonObject));
        self::assertTrue($encryptor->needsEncryptionOrRotation($legacyJsonObject));
        self::assertSame([1 => 'Betriebsausflug Kita', 2 => 'Feiertag'], $encryptor->decryptJsonPayload($legacyJsonObject));

        $legacyJsonList = '["alpha","beta"]';
        self::assertSame(['alpha', 'beta'], $encryptor->decryptJsonPayload($legacyJsonList));
    }

    public function testLegacyPlaintextStringsAreReadTransparentlyAndFlaggedForEncryption(): void
    {
        $cipher = new OpenSslSecretCipher('app-secret-2026', 'dedicated-key-2026-abcdef');
        $encryptor = new DatabaseFieldEncryptor($cipher);

        $legacyPlaintext = '1992-05-14';
        self::assertFalse($encryptor->isEncrypted($legacyPlaintext));
        self::assertTrue($encryptor->isLegacyPlaintext($legacyPlaintext));
        self::assertTrue($encryptor->needsEncryptionOrRotation($legacyPlaintext));
        self::assertSame($legacyPlaintext, $encryptor->decryptNullableString($legacyPlaintext));

        $rotated = $encryptor->rotateStoredValue($legacyPlaintext, $cipher);
        self::assertStringStartsWith('v2:', $rotated);
        self::assertSame($legacyPlaintext, $encryptor->decryptNullableString($rotated));
        self::assertFalse($encryptor->needsEncryptionOrRotation($rotated));
    }

    public function testTamperedOrWrongKeyCiphertextThrowsAndNeverReturnsRawCiphertext(): void
    {
        $cipher = new OpenSslSecretCipher('app-secret-2026', 'dedicated-key-2026-abcdef');
        $otherCipher = new OpenSslSecretCipher('app-secret-2026', 'completely-different-key-9999');
        $encryptor = new DatabaseFieldEncryptor($cipher);
        $otherEncryptor = new DatabaseFieldEncryptor($otherCipher);

        $ciphertext = $encryptor->encryptString('Geheime Krankheitsnotiz');

        // Tamper with ciphertext
        $tampered = substr($ciphertext, 0, -4).'AAAA';
        try {
            $encryptor->decryptNullableString($tampered);
            self::fail('Expected tampered v2 ciphertext to throw SecretEncryptionException.');
        } catch (SecretEncryptionException $exception) {
            self::assertNotEmpty($exception->getMessage());
        }

        // Wrong key must throw
        try {
            $otherEncryptor->decryptNullableString($ciphertext);
            self::fail('Expected wrong-key v2 ciphertext to throw SecretEncryptionException.');
        } catch (SecretEncryptionException $exception) {
            self::assertNotEmpty($exception->getMessage());
        }

        // Structurally valid but corrupt v1 ciphertext (valid base64 >= 28 raw bytes) must throw
        try {
            $encryptor->decryptNullableString('v1:'.base64_encode(str_repeat('X', 32)));
            self::fail('Expected corrupt v1 ciphertext to throw SecretEncryptionException.');
        } catch (SecretEncryptionException $exception) {
            self::assertNotEmpty($exception->getMessage());
        }
    }

    public function testPlaintextStartingWithVersionPrefixIsEncryptedAndRoundtripsCleanly(): void
    {
        $cipher = new OpenSslSecretCipher('app-secret-2026', 'dedicated-key-2026-abcdef');
        $encryptor = new DatabaseFieldEncryptor($cipher);

        foreach ([
            'v2: korrigierter Urlaubsantrag',
            'v1: Test',
            'v1:not-valid-base64!!!',
            'v2:'.base64_encode('too-short'),
        ] as $userPlaintext) {
            self::assertFalse($encryptor->isEncrypted($userPlaintext));
            self::assertTrue($encryptor->isLegacyPlaintext($userPlaintext));
            self::assertTrue($encryptor->needsEncryptionOrRotation($userPlaintext));
            self::assertSame($userPlaintext, $encryptor->decryptNullableString($userPlaintext));

            $ciphertext = $encryptor->encryptString($userPlaintext);
            self::assertNotSame($userPlaintext, $ciphertext);
            self::assertStringStartsWith('v2:', $ciphertext);
            self::assertTrue($encryptor->isEncrypted($ciphertext));
            self::assertSame($userPlaintext, $encryptor->decryptString($ciphertext));
            self::assertSame($ciphertext, $encryptor->encryptString($ciphertext));
        }
    }

    public function testNeedsEncryptionOrRotationDetectsOldKeyAndRotatesCleanly(): void
    {
        $oldKey = 'old-key-2025-rotation';
        $newKey = 'new-key-2026-rotation';

        $oldCipher = new OpenSslSecretCipher('app-secret', $oldKey);
        $newCipherWithPrevious = new OpenSslSecretCipher('app-secret', $newKey, $oldKey);
        $newCipherOnly = new OpenSslSecretCipher('app-secret', $newKey);

        $oldEncryptor = new DatabaseFieldEncryptor($oldCipher);
        $newEncryptor = new DatabaseFieldEncryptor($newCipherWithPrevious);

        $oldCiphertext = $oldEncryptor->encryptString('Alte Notiz unter Schluessel 2025');

        self::assertTrue($newEncryptor->isEncrypted($oldCiphertext));
        self::assertFalse($newEncryptor->isLegacyPlaintext($oldCiphertext));
        self::assertTrue($newEncryptor->needsEncryptionOrRotation($oldCiphertext, $newCipherWithPrevious));

        $rotatedCiphertext = $newEncryptor->rotateStoredValue($oldCiphertext, $newCipherWithPrevious);
        self::assertStringStartsWith('v2:', $rotatedCiphertext);
        self::assertNotSame($oldCiphertext, $rotatedCiphertext);
        self::assertFalse($newEncryptor->needsEncryptionOrRotation($rotatedCiphertext, $newCipherOnly));
        self::assertSame('Alte Notiz unter Schluessel 2025', (new DatabaseFieldEncryptor($newCipherOnly))->decryptString($rotatedCiphertext));
    }
}
