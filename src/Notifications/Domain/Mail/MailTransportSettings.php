<?php

declare(strict_types=1);

namespace App\Notifications\Domain\Mail;

final readonly class MailTransportSettings
{
    public const string ENCRYPTION_TLS = 'tls';
    public const string ENCRYPTION_SSL = 'ssl';
    public const string ENCRYPTION_NONE = 'none';

    public function __construct(
        public ?string $smtpHost = null,
        public ?int $smtpPort = null,
        public string $smtpEncryption = self::ENCRYPTION_TLS,
        public ?string $smtpUsername = null,
        public ?string $oauthTokenUrl = null,
        public ?string $oauthTenantId = null,
        public ?string $oauthClientId = null,
        public ?string $oauthScope = null,
        public ?string $graphSenderUser = null,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $rawPort = $data['smtpPort'] ?? null;
        $port = is_numeric($rawPort) ? (int) $rawPort : null;

        $encryption = is_string($data['smtpEncryption'] ?? null)
            ? strtolower(trim($data['smtpEncryption']))
            : self::ENCRYPTION_TLS;

        return new self(
            smtpHost: self::normalizeNullableString($data['smtpHost'] ?? null),
            smtpPort: $port,
            smtpEncryption: $encryption !== '' ? $encryption : self::ENCRYPTION_TLS,
            smtpUsername: self::normalizeNullableString($data['smtpUsername'] ?? null),
            oauthTokenUrl: self::normalizeNullableString($data['oauthTokenUrl'] ?? null),
            oauthTenantId: self::normalizeNullableString($data['oauthTenantId'] ?? null),
            oauthClientId: self::normalizeNullableString($data['oauthClientId'] ?? null),
            oauthScope: self::normalizeNullableString($data['oauthScope'] ?? null),
            graphSenderUser: self::normalizeNullableString($data['graphSenderUser'] ?? null),
        );
    }

    /**
     * @return array<string, int|string|null>
     */
    public function toArray(): array
    {
        return [
            'smtpHost' => $this->smtpHost,
            'smtpPort' => $this->smtpPort,
            'smtpEncryption' => $this->smtpEncryption,
            'smtpUsername' => $this->smtpUsername,
            'oauthTokenUrl' => $this->oauthTokenUrl,
            'oauthTenantId' => $this->oauthTenantId,
            'oauthClientId' => $this->oauthClientId,
            'oauthScope' => $this->oauthScope,
            'graphSenderUser' => $this->graphSenderUser,
        ];
    }

    private static function normalizeNullableString(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }
}
