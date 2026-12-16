<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Identity\Infrastructure\Security\WebAuthnPasskeyService;
use CBOR\ByteStringObject;
use CBOR\MapItem;
use CBOR\MapObject;
use CBOR\NegativeIntegerObject;
use CBOR\TextStringObject;
use CBOR\UnsignedIntegerObject;

/**
 * Software-simulated ES256 WebAuthn authenticator for deterministic cryptographic tests.
 */
final readonly class SoftwareWebAuthnAuthenticator
{
    private \OpenSSLAsymmetricKey $privateKey;
    private string $credentialIdRaw;
    private string $cosePublicKeyBytes;

    public function __construct(?string $credentialIdRaw = null)
    {
        $key = self::generateEcKeyPair();

        $details = openssl_pkey_get_details($key);
        if (!is_array($details) || !isset($details['ec']['x'], $details['ec']['y'])) {
            throw new \RuntimeException('Failed to extract EC key coordinates.');
        }

        $x = str_pad((string) $details['ec']['x'], 32, "\x00", STR_PAD_LEFT);
        $y = str_pad((string) $details['ec']['y'], 32, "\x00", STR_PAD_LEFT);

        $coseMap = MapObject::create([
            MapItem::create(UnsignedIntegerObject::create(1), UnsignedIntegerObject::create(2)),
            MapItem::create(UnsignedIntegerObject::create(3), NegativeIntegerObject::create(-7)),
            MapItem::create(NegativeIntegerObject::create(-1), UnsignedIntegerObject::create(1)),
            MapItem::create(NegativeIntegerObject::create(-2), ByteStringObject::create($x)),
            MapItem::create(NegativeIntegerObject::create(-3), ByteStringObject::create($y)),
        ]);

        $this->privateKey = $key;
        $this->credentialIdRaw = $credentialIdRaw ?? random_bytes(32);
        $this->cosePublicKeyBytes = (string) $coseMap;
    }

    public function getCredentialIdBase64Url(): string
    {
        return WebAuthnPasskeyService::base64UrlEncode($this->credentialIdRaw);
    }

    /**
     * @return array<string, mixed>
     */
    public function createAttestationCredential(
        string $challengeBase64Url,
        string $rpId,
        string $origin,
        int $signCount = 0,
        bool $userPresent = true,
        bool $userVerified = true,
    ): array {
        $clientDataJson = json_encode([
            'type' => 'webauthn.create',
            'challenge' => $challengeBase64Url,
            'origin' => $origin,
            'crossOrigin' => false,
        ], JSON_THROW_ON_ERROR);

        $flags = 0x40; // AT flag
        if ($userPresent) {
            $flags |= 0x01;
        }
        if ($userVerified) {
            $flags |= 0x04;
        }

        $authData = hash('sha256', $rpId, true)
            .chr($flags)
            .pack('N', $signCount)
            .str_repeat("\x00", 16)
            .pack('n', strlen($this->credentialIdRaw))
            .$this->credentialIdRaw
            .$this->cosePublicKeyBytes;

        $attestationObject = (string) MapObject::create([
            MapItem::create(TextStringObject::create('fmt'), TextStringObject::create('none')),
            MapItem::create(TextStringObject::create('attStmt'), MapObject::create([])),
            MapItem::create(TextStringObject::create('authData'), ByteStringObject::create($authData)),
        ]);

        $credIdB64Url = $this->getCredentialIdBase64Url();

        return [
            'id' => $credIdB64Url,
            'rawId' => $credIdB64Url,
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => WebAuthnPasskeyService::base64UrlEncode($clientDataJson),
                'attestationObject' => WebAuthnPasskeyService::base64UrlEncode($attestationObject),
                'transports' => ['internal'],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function createAssertionCredential(
        string $challengeBase64Url,
        string $rpId,
        string $origin,
        ?string $userHandle,
        int $signCount = 1,
        bool $userPresent = true,
        bool $userVerified = true,
    ): array {
        $clientDataJson = json_encode([
            'type' => 'webauthn.get',
            'challenge' => $challengeBase64Url,
            'origin' => $origin,
            'crossOrigin' => false,
        ], JSON_THROW_ON_ERROR);

        $flags = 0;
        if ($userPresent) {
            $flags |= 0x01;
        }
        if ($userVerified) {
            $flags |= 0x04;
        }

        $authData = hash('sha256', $rpId, true)
            .chr($flags)
            .pack('N', $signCount);

        $signedData = $authData.hash('sha256', $clientDataJson, true);
        $signature = '';
        $ok = openssl_sign($signedData, $signature, $this->privateKey, OPENSSL_ALGO_SHA256);
        if (!$ok) {
            throw new \RuntimeException('Failed to sign WebAuthn assertion.');
        }

        $credIdB64Url = $this->getCredentialIdBase64Url();

        return [
            'id' => $credIdB64Url,
            'rawId' => $credIdB64Url,
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => WebAuthnPasskeyService::base64UrlEncode($clientDataJson),
                'authenticatorData' => WebAuthnPasskeyService::base64UrlEncode($authData),
                'signature' => WebAuthnPasskeyService::base64UrlEncode($signature),
                'userHandle' => $userHandle !== null ? WebAuthnPasskeyService::base64UrlEncode($userHandle) : null,
            ],
        ];
    }

    private static function generateEcKeyPair(): \OpenSSLAsymmetricKey
    {
        $config = [
            'private_key_type' => OPENSSL_KEYTYPE_EC,
            'curve_name' => 'prime256v1',
        ];

        $key = @openssl_pkey_new($config);
        if ($key !== false) {
            return $key;
        }

        // On Windows/XAMPP where OPENSSL_CONF is unset, provide a minimal temporary openssl.cnf
        $tempConfig = tempnam(sys_get_temp_dir(), 'webauthn_openssl_');
        if ($tempConfig === false) {
            throw new \RuntimeException('Failed to create temporary OpenSSL config file.');
        }

        try {
            file_put_contents($tempConfig, "[req]\ndistinguished_name = req_dn\n[req_dn]\n");
            $config['config'] = $tempConfig;
            $key = openssl_pkey_new($config);
            if ($key === false) {
                throw new \RuntimeException('Failed to generate EC P-256 keypair via OpenSSL.');
            }

            return $key;
        } finally {
            @unlink($tempConfig);
        }
    }
}
