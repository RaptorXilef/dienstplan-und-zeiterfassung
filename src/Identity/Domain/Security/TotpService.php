<?php

declare(strict_types=1);

namespace App\Identity\Domain\Security;

use App\SharedKernel\Domain\ClockInterface;

final readonly class TotpService
{
    public const int PERIOD_SECONDS = 30;
    public const int DIGITS = 6;
    private const int SECRET_BYTES = 20;
    private const string BASE32_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public function __construct(
        private ClockInterface $clock,
    ) {
    }

    public function generateSecret(): string
    {
        return $this->base32Encode(random_bytes(self::SECRET_BYTES));
    }

    public function currentTimeSlice(?\DateTimeImmutable $at = null, ?TotpConfig $config = null): int
    {
        $effectiveConfig = $config ?? TotpConfig::default();
        $timestamp = ($at ?? $this->clock->now())->getTimestamp();
        if ($timestamp < 0) {
            throw new \InvalidArgumentException('Timestamp must not be negative.');
        }

        return intdiv($timestamp, $effectiveConfig->period);
    }

    public function computeCode(
        string $base32Secret,
        ?\DateTimeImmutable $at = null,
        ?TotpConfig $config = null,
    ): string {
        $effectiveConfig = $config ?? TotpConfig::default();

        return $this->computeCodeForTimeSlice(
            $base32Secret,
            $this->currentTimeSlice($at, $effectiveConfig),
            $effectiveConfig,
        );
    }

    public function computeCodeForTimeSlice(
        string $base32Secret,
        int $timeSlice,
        ?TotpConfig $config = null,
    ): string {
        if ($timeSlice < 0) {
            throw new \InvalidArgumentException('Time slice must not be negative.');
        }

        $effectiveConfig = $config ?? TotpConfig::default();
        $rawSecret = $this->base32Decode($base32Secret);
        $counter = pack('J', $timeSlice);
        $hash = hash_hmac($effectiveConfig->algorithm->value, $counter, $rawSecret, true);

        $hashLength = strlen($hash);
        $offset = ord($hash[$hashLength - 1]) & 0x0F;
        $binary = ((ord($hash[$offset]) & 0x7F) << 24)
            | ((ord($hash[$offset + 1]) & 0xFF) << 16)
            | ((ord($hash[$offset + 2]) & 0xFF) << 8)
            | (ord($hash[$offset + 3]) & 0xFF);

        $otp = $binary % (10 ** $effectiveConfig->digits);

        return str_pad((string) $otp, $effectiveConfig->digits, '0', STR_PAD_LEFT);
    }

    /**
     * Verifies a TOTP code with +/- $window time-step drift tolerance and optional replay protection.
     *
     * Returns the matched integer time-slice when valid (and strictly greater than $lastUsedTimeSlice),
     * or null when invalid or replayed.
     */
    public function verifyCode(
        string $base32Secret,
        string $code,
        ?int $lastUsedTimeSlice = null,
        int $window = 1,
        ?\DateTimeImmutable $at = null,
        ?TotpConfig $config = null,
    ): ?int {
        $effectiveConfig = $config ?? TotpConfig::default();
        $normalized = preg_replace('/[\s-]+/', '', trim($code));
        $pattern = sprintf('/^\d{%d}$/', $effectiveConfig->digits);

        if (!is_string($normalized) || preg_match($pattern, $normalized) !== 1) {
            return null;
        }

        if ($window < 0) {
            throw new \InvalidArgumentException('Drift window must not be negative.');
        }

        $currentSlice = $this->currentTimeSlice($at, $effectiveConfig);
        $matchedSlice = null;

        for ($offset = -$window; $offset <= $window; ++$offset) {
            $candidateSlice = $currentSlice + $offset;
            if ($candidateSlice < 0) {
                continue;
            }

            $expected = $this->computeCodeForTimeSlice($base32Secret, $candidateSlice, $effectiveConfig);
            if (hash_equals($expected, $normalized) && $matchedSlice === null) {
                $matchedSlice = $candidateSlice;
            }
        }

        if ($matchedSlice === null) {
            return null;
        }

        if ($lastUsedTimeSlice !== null && $matchedSlice <= $lastUsedTimeSlice) {
            return null;
        }

        return $matchedSlice;
    }

    public function buildProvisioningUri(
        string $base32Secret,
        string $accountEmail,
        string $issuer = 'Dienstplan & Zeiterfassung',
        ?TotpConfig $config = null,
    ): string {
        $effectiveConfig = $config ?? TotpConfig::default();
        $normalizedSecret = $this->normalizeBase32($base32Secret);
        // Validate secret decodability
        $this->base32Decode($normalizedSecret);

        $trimmedEmail = trim($accountEmail);
        $trimmedIssuer = trim($issuer);

        if ($trimmedEmail === '' || $trimmedIssuer === '') {
            throw new \InvalidArgumentException('Account email and issuer must not be empty.');
        }

        return sprintf(
            'otpauth://totp/%s:%s?secret=%s&issuer=%s&algorithm=%s&digits=%d&period=%d',
            rawurlencode($trimmedIssuer),
            rawurlencode($trimmedEmail),
            rawurlencode($normalizedSecret),
            rawurlencode($trimmedIssuer),
            $effectiveConfig->algorithm->otpAuthLabel(),
            $effectiveConfig->digits,
            $effectiveConfig->period,
        );
    }

    public function base32Encode(string $binary): string
    {
        if ($binary === '') {
            return '';
        }

        $output = '';
        $buffer = 0;
        $bitsLeft = 0;
        $length = strlen($binary);

        for ($i = 0; $i < $length; ++$i) {
            $buffer = ($buffer << 8) | ord($binary[$i]);
            $bitsLeft += 8;

            while ($bitsLeft >= 5) {
                $bitsLeft -= 5;
                $index = ($buffer >> $bitsLeft) & 0x1F;
                $output .= self::BASE32_ALPHABET[$index];
            }
        }

        if ($bitsLeft > 0) {
            $index = ($buffer << (5 - $bitsLeft)) & 0x1F;
            $output .= self::BASE32_ALPHABET[$index];
        }

        return $output;
    }

    public function base32Decode(string $encoded): string
    {
        $normalized = $this->normalizeBase32($encoded);
        if ($normalized === '') {
            throw new \InvalidArgumentException('Base32 secret must not be empty.');
        }

        $output = '';
        $buffer = 0;
        $bitsLeft = 0;
        $length = strlen($normalized);

        for ($i = 0; $i < $length; ++$i) {
            $char = $normalized[$i];
            $value = strpos(self::BASE32_ALPHABET, $char);
            if ($value === false) {
                throw new \InvalidArgumentException(sprintf('Invalid Base32 character "%s".', $char));
            }

            $buffer = ($buffer << 5) | $value;
            $bitsLeft += 5;

            if ($bitsLeft >= 8) {
                $bitsLeft -= 8;
                $output .= chr(($buffer >> $bitsLeft) & 0xFF);
            }
        }

        if ($output === '') {
            throw new \InvalidArgumentException('Decoded Base32 secret must not be empty.');
        }

        return $output;
    }

    private function normalizeBase32(string $encoded): string
    {
        $cleaned = preg_replace('/[\s=-]+/', '', strtoupper(trim($encoded)));

        return is_string($cleaned) ? $cleaned : '';
    }
}
