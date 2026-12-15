<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Security;

use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class KioskDeviceCookieManager
{
    public const string COOKIE_NAME = 'kiosk_device_id';
    private const int UNLIMITED_COOKIE_YEARS = 10;

    public function readRawToken(Request $request): ?string
    {
        $raw = $request->cookies->get(self::COOKIE_NAME);
        if (!is_string($raw)) {
            return null;
        }

        $trimmed = strtolower(trim($raw));
        if (preg_match('/^[a-f0-9]{64}$/', $trimmed) !== 1) {
            return null;
        }

        return $trimmed;
    }

    public function readTokenHash(Request $request): ?string
    {
        $rawToken = $this->readRawToken($request);
        if ($rawToken === null) {
            return null;
        }

        return self::hashToken($rawToken);
    }

    /**
     * @return array{rawToken: string, tokenHash: string, isNew: bool}
     */
    public function resolveOrCreateToken(Request $request): array
    {
        $existing = $this->readRawToken($request);
        if ($existing !== null) {
            return [
                'rawToken' => $existing,
                'tokenHash' => self::hashToken($existing),
                'isNew' => false,
            ];
        }

        $newRawToken = bin2hex(random_bytes(32));

        return [
            'rawToken' => $newRawToken,
            'tokenHash' => self::hashToken($newRawToken),
            'isNew' => true,
        ];
    }

    public function attachCookie(
        Response $response,
        Request $request,
        string $rawToken,
        \DateTimeImmutable $now,
        ?\DateTimeImmutable $expiresAt,
    ): void {
        $cookieExpire = $expiresAt ?? $now->modify(sprintf('+%d years', self::UNLIMITED_COOKIE_YEARS));

        $cookie = Cookie::create(
            name: self::COOKIE_NAME,
            value: $rawToken,
            expire: $cookieExpire,
            path: '/kiosk',
            domain: null,
            secure: $request->isSecure(),
            httpOnly: true,
            raw: false,
            sameSite: Cookie::SAMESITE_LAX,
        );

        $response->headers->setCookie($cookie);
    }

    public static function hashToken(string $rawToken): string
    {
        return hash('sha256', strtolower(trim($rawToken)));
    }
}
