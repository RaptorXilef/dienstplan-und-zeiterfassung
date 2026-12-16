<?php

declare(strict_types=1);

namespace App\Notifications\Domain\Mail;

final readonly class MailSecretCredentials
{
    public function __construct(
        public ?string $smtpPassword = null,
        public ?string $oauthClientSecret = null,
        public ?string $oauthRefreshToken = null,
        public ?string $apiKey = null,
    ) {
    }

    public static function empty(): self
    {
        return new self();
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            smtpPassword: self::normalizeSecret($data['smtpPassword'] ?? null),
            oauthClientSecret: self::normalizeSecret($data['oauthClientSecret'] ?? null),
            oauthRefreshToken: self::normalizeSecret($data['oauthRefreshToken'] ?? null),
            apiKey: self::normalizeSecret($data['apiKey'] ?? null),
        );
    }

    /**
     * @return array<string, ?string>
     */
    public function toArray(): array
    {
        return [
            'smtpPassword' => $this->smtpPassword,
            'oauthClientSecret' => $this->oauthClientSecret,
            'oauthRefreshToken' => $this->oauthRefreshToken,
            'apiKey' => $this->apiKey,
        ];
    }

    public function isEmpty(): bool
    {
        return $this->smtpPassword === null
            && $this->oauthClientSecret === null
            && $this->oauthRefreshToken === null
            && $this->apiKey === null;
    }

    /**
     * @return list<string>
     */
    public function nonEmptySecretValues(): array
    {
        $values = [];
        foreach ([$this->smtpPassword, $this->oauthClientSecret, $this->oauthRefreshToken, $this->apiKey] as $candidate) {
            if ($candidate !== null && $candidate !== '') {
                $values[] = $candidate;
            }
        }

        return $values;
    }

    /**
     * @return array{smtpPassword: bool, oauthClientSecret: bool, oauthRefreshToken: bool, apiKey: bool}
     */
    public function presenceFlags(): array
    {
        return [
            'smtpPassword' => $this->smtpPassword !== null,
            'oauthClientSecret' => $this->oauthClientSecret !== null,
            'oauthRefreshToken' => $this->oauthRefreshToken !== null,
            'apiKey' => $this->apiKey !== null,
        ];
    }

    public function mergeWithInput(
        ?string $newSmtpPassword,
        bool $clearSmtpPassword,
        ?string $newOauthClientSecret,
        bool $clearOauthClientSecret,
        ?string $newOauthRefreshToken,
        bool $clearOauthRefreshToken,
        ?string $newApiKey,
        bool $clearApiKey,
    ): self {
        return new self(
            smtpPassword: self::resolveUpdatedSecret($this->smtpPassword, $newSmtpPassword, $clearSmtpPassword),
            oauthClientSecret: self::resolveUpdatedSecret($this->oauthClientSecret, $newOauthClientSecret, $clearOauthClientSecret),
            oauthRefreshToken: self::resolveUpdatedSecret($this->oauthRefreshToken, $newOauthRefreshToken, $clearOauthRefreshToken),
            apiKey: self::resolveUpdatedSecret($this->apiKey, $newApiKey, $clearApiKey),
        );
    }

    private static function resolveUpdatedSecret(?string $existing, ?string $submitted, bool $clear): ?string
    {
        if ($clear) {
            return null;
        }

        $normalized = self::normalizeSecret($submitted);
        if ($normalized !== null) {
            return $normalized;
        }

        return $existing;
    }

    private static function normalizeSecret(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        return $value !== '' ? $value : null;
    }
}
