<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Security;

use App\Identity\Domain\Security\TotpConfig;
use App\SharedKernel\Domain\UserId;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

final readonly class MfaSessionState
{
    public const int MAX_FAILED_ATTEMPTS = 5;
    public const int CHALLENGE_TTL_SECONDS = 300;

    private const string KEY_VERIFIED_USER_ID = '_identity_mfa.verified_user_id';
    private const string KEY_SETUP_REQUIRED = '_identity_mfa.setup_required';
    private const string KEY_FAILED_ATTEMPTS = '_identity_mfa.failed_attempts';
    private const string KEY_TARGET_PATH = '_identity_mfa.target_path';
    private const string KEY_PENDING_TOTP_SECRET = '_identity_mfa.pending_totp_secret';
    private const string KEY_PENDING_TOTP_USER_ID = '_identity_mfa.pending_totp_user_id';
    private const string KEY_PENDING_TOTP_CONFIG = '_identity_mfa.pending_totp_config';
    private const string KEY_FLASH_RECOVERY_CODES = '_identity_mfa.flash_recovery_codes';
    private const string KEY_WEBAUTHN_CHALLENGE = '_identity_mfa.webauthn_challenge';

    public function __construct(
        private RequestStack $requestStack,
    ) {
    }

    public function isVerifiedFor(UserId $userId): bool
    {
        $session = $this->session();
        if ($session === null) {
            return false;
        }

        $verifiedUserId = $session->get(self::KEY_VERIFIED_USER_ID);

        return is_string($verifiedUserId) && hash_equals($userId->toString(), $verifiedUserId);
    }

    public function markVerified(UserId $userId): void
    {
        $session = $this->session();
        if ($session === null) {
            return;
        }

        $session->set(self::KEY_VERIFIED_USER_ID, $userId->toString());
        $session->set(self::KEY_SETUP_REQUIRED, false);
        $session->set(self::KEY_FAILED_ATTEMPTS, 0);
    }

    public function clearVerified(): void
    {
        $session = $this->session();
        if ($session === null) {
            return;
        }

        $session->remove(self::KEY_VERIFIED_USER_ID);
    }

    public function resetForNewLogin(bool $setupRequired = false): void
    {
        $session = $this->session();
        if ($session === null) {
            return;
        }

        $session->remove(self::KEY_VERIFIED_USER_ID);
        $session->set(self::KEY_SETUP_REQUIRED, $setupRequired);
        $session->set(self::KEY_FAILED_ATTEMPTS, 0);
        $session->remove(self::KEY_PENDING_TOTP_SECRET);
        $session->remove(self::KEY_PENDING_TOTP_USER_ID);
        $session->remove(self::KEY_PENDING_TOTP_CONFIG);
        $session->remove(self::KEY_WEBAUTHN_CHALLENGE);
    }

    public function isSetupRequired(): bool
    {
        $session = $this->session();
        if ($session === null) {
            return false;
        }

        return $session->get(self::KEY_SETUP_REQUIRED, false) === true;
    }

    public function setSetupRequired(bool $required): void
    {
        $session = $this->session();
        if ($session === null) {
            return;
        }

        $session->set(self::KEY_SETUP_REQUIRED, $required);
    }

    public function incrementFailedAttempts(): int
    {
        $session = $this->session();
        if ($session === null) {
            return 1;
        }

        $next = $this->getFailedAttempts() + 1;
        $session->set(self::KEY_FAILED_ATTEMPTS, $next);

        return $next;
    }

    public function getFailedAttempts(): int
    {
        $session = $this->session();
        if ($session === null) {
            return 0;
        }

        $raw = $session->get(self::KEY_FAILED_ATTEMPTS, 0);

        return is_int($raw) && $raw >= 0 ? $raw : 0;
    }

    public function resetFailedAttempts(): void
    {
        $session = $this->session();
        if ($session === null) {
            return;
        }

        $session->set(self::KEY_FAILED_ATTEMPTS, 0);
    }

    public function rememberTargetPath(string $path): void
    {
        $session = $this->session();
        if ($session === null) {
            return;
        }

        $safe = self::sanitizeRelativePath($path);
        if ($safe !== null) {
            $session->set(self::KEY_TARGET_PATH, $safe);
        }
    }

    public function consumeTargetPath(): ?string
    {
        $session = $this->session();
        if ($session === null) {
            return null;
        }

        $raw = $session->remove(self::KEY_TARGET_PATH);

        return is_string($raw) ? self::sanitizeRelativePath($raw) : null;
    }

    public function storePendingTotpSecret(UserId $userId, string $base32Secret, ?TotpConfig $config = null): void
    {
        $session = $this->session();
        if ($session === null) {
            return;
        }

        $effectiveConfig = $config ?? TotpConfig::default();

        $session->set(self::KEY_PENDING_TOTP_USER_ID, $userId->toString());
        $session->set(self::KEY_PENDING_TOTP_SECRET, $base32Secret);
        $session->set(self::KEY_PENDING_TOTP_CONFIG, $effectiveConfig->toArray());
    }

    public function getPendingTotpSecret(UserId $userId): ?string
    {
        $session = $this->session();
        if ($session === null) {
            return null;
        }

        $storedUserId = $session->get(self::KEY_PENDING_TOTP_USER_ID);
        $secret = $session->get(self::KEY_PENDING_TOTP_SECRET);

        if (!is_string($storedUserId) || !is_string($secret) || !hash_equals($userId->toString(), $storedUserId)) {
            return null;
        }

        return $secret !== '' ? $secret : null;
    }

    public function getPendingTotpConfig(UserId $userId): ?TotpConfig
    {
        if ($this->getPendingTotpSecret($userId) === null) {
            return null;
        }

        $session = $this->session();
        if ($session === null) {
            return null;
        }

        $raw = $session->get(self::KEY_PENDING_TOTP_CONFIG);
        if (!is_array($raw)) {
            return TotpConfig::default();
        }

        $algorithm = $raw['algorithm'] ?? null;
        $digits = $raw['digits'] ?? null;
        $period = $raw['period'] ?? null;

        if (!is_string($algorithm) || !is_int($digits) || !is_int($period)) {
            return TotpConfig::default();
        }

        try {
            return TotpConfig::fromPrimitives($algorithm, $digits, $period);
        } catch (\InvalidArgumentException) {
            return TotpConfig::default();
        }
    }

    public function clearPendingTotpSecret(): void
    {
        $session = $this->session();
        if ($session === null) {
            return;
        }

        $session->remove(self::KEY_PENDING_TOTP_SECRET);
        $session->remove(self::KEY_PENDING_TOTP_USER_ID);
        $session->remove(self::KEY_PENDING_TOTP_CONFIG);
    }

    /**
     * @param list<string> $plainCodes
     */
    public function flashRecoveryCodes(array $plainCodes): void
    {
        $session = $this->session();
        if ($session === null) {
            return;
        }

        $session->set(self::KEY_FLASH_RECOVERY_CODES, $plainCodes);
    }

    /**
     * @return list<string>|null
     */
    public function consumeFlashedRecoveryCodes(): ?array
    {
        $session = $this->session();
        if ($session === null) {
            return null;
        }

        $raw = $session->remove(self::KEY_FLASH_RECOVERY_CODES);
        if (!is_array($raw)) {
            return null;
        }

        $codes = [];
        foreach ($raw as $item) {
            if (is_string($item) && $item !== '') {
                $codes[] = $item;
            }
        }

        return $codes !== [] ? $codes : null;
    }

    public function storeWebAuthnChallenge(
        string $purpose,
        string $optionsJson,
        ?string $userId,
        string $rpId,
        string $origin,
        int $expiresAt,
    ): void {
        $session = $this->session();
        if ($session === null) {
            return;
        }

        $session->set(self::KEY_WEBAUTHN_CHALLENGE, [
            'purpose' => $purpose,
            'options_json' => $optionsJson,
            'user_id' => $userId,
            'rp_id' => $rpId,
            'origin' => $origin,
            'expires_at' => $expiresAt,
        ]);
    }

    /**
     * Consumes and returns the stored WebAuthn challenge (single-use).
     *
     * @return array{purpose: string, options_json: string, user_id: ?string, rp_id: string, origin: string, expires_at: int}|null
     */
    public function consumeWebAuthnChallenge(string $expectedPurpose): ?array
    {
        $session = $this->session();
        if ($session === null) {
            return null;
        }

        $raw = $session->remove(self::KEY_WEBAUTHN_CHALLENGE);
        if (!is_array($raw)) {
            return null;
        }

        $purpose = $raw['purpose'] ?? null;
        $optionsJson = $raw['options_json'] ?? null;
        $userId = $raw['user_id'] ?? null;
        $rpId = $raw['rp_id'] ?? null;
        $origin = $raw['origin'] ?? null;
        $expiresAt = $raw['expires_at'] ?? null;

        if (
            !is_string($purpose)
            || $purpose !== $expectedPurpose
            || !is_string($optionsJson)
            || $optionsJson === ''
            || ($userId !== null && !is_string($userId))
            || !is_string($rpId)
            || $rpId === ''
            || !is_string($origin)
            || $origin === ''
            || !is_int($expiresAt)
        ) {
            return null;
        }

        return [
            'purpose' => $purpose,
            'options_json' => $optionsJson,
            'user_id' => $userId,
            'rp_id' => $rpId,
            'origin' => $origin,
            'expires_at' => $expiresAt,
        ];
    }

    public static function sanitizeRelativePath(string $path): ?string
    {
        $trimmed = trim($path);
        if ($trimmed === '' || !str_starts_with($trimmed, '/') || str_starts_with($trimmed, '//')) {
            return null;
        }

        if (str_contains($trimmed, "\r") || str_contains($trimmed, "\n") || str_contains($trimmed, '\\')) {
            return null;
        }

        $pathOnly = parse_url($trimmed, PHP_URL_PATH);
        if (!is_string($pathOnly) || $pathOnly === '') {
            return null;
        }

        if (
            $pathOnly === '/login'
            || str_starts_with($pathOnly, '/login/')
            || $pathOnly === '/logout'
            || $pathOnly === '/mfa/verify'
            || str_starts_with($pathOnly, '/mfa/')
        ) {
            return null;
        }

        return $trimmed;
    }

    private function session(): ?SessionInterface
    {
        $request = $this->requestStack->getMainRequest();
        if ($request === null || !$request->hasSession()) {
            return null;
        }

        return $request->getSession();
    }
}
