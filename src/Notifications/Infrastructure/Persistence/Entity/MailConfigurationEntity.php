<?php

declare(strict_types=1);

namespace App\Notifications\Infrastructure\Persistence\Entity;

use App\Contracts\Notifications\MailDriverType;
use App\Contracts\Notifications\MailScopeType;
use App\Contracts\Notifications\MailTriggerSettings;
use App\Notifications\Domain\Mail\MailConfigurationSnapshot;
use App\Notifications\Domain\Mail\MailTransportSettings;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'mail_configurations')]
#[ORM\UniqueConstraint(name: 'uniq_mail_config_scope_key', columns: ['scope_key'])]
#[ORM\Index(name: 'idx_mail_config_scope_lookup', columns: ['scope_type', 'scope_target_id'])]
#[ORM\Index(name: 'idx_mail_config_custom_cron', columns: ['custom_cron_enabled', 'is_active'])]
class MailConfigurationEntity
{
    public const int DEFAULT_RATE_LIMIT_PER_RUN = 20;
    public const int DEFAULT_RATE_LIMIT_PER_HOUR = 60;
    public const int DEFAULT_RATE_LIMIT_PER_DAY = 300;
    #[ORM\Id]
    #[ORM\Column(type: Types::STRING, length: 36)]
    private string $id;

    #[ORM\Column(name: 'scope_key', type: Types::STRING, length: 64)]
    private string $scopeKey;

    #[ORM\Column(name: 'scope_type', type: Types::STRING, length: 32, enumType: MailScopeType::class)]
    private MailScopeType $scopeType;

    #[ORM\Column(name: 'scope_target_id', type: Types::STRING, length: 36, nullable: true)]
    private ?string $scopeTargetId;

    #[ORM\Column(name: 'is_active', type: Types::BOOLEAN, options: ['default' => false])]
    private bool $isActive;

    #[ORM\Column(name: 'global_fallback_allowed', type: Types::BOOLEAN, options: ['default' => false])]
    private bool $globalFallbackAllowed;

    #[ORM\Column(name: 'driver', type: Types::STRING, length: 32, enumType: MailDriverType::class)]
    private MailDriverType $driver;

    #[ORM\Column(name: 'from_email', type: Types::STRING, length: 180)]
    private string $fromEmail;

    #[ORM\Column(name: 'from_name', type: Types::STRING, length: 120)]
    private string $fromName;

    #[ORM\Column(name: 'reply_to_email', type: Types::STRING, length: 180, nullable: true)]
    private ?string $replyToEmail;

    /**
     * @var array<string, int|string|null>
     */
    #[ORM\Column(name: 'settings_json', type: Types::JSON)]
    private array $settingsJson;

    #[ORM\Column(name: 'encrypted_secrets_json', type: Types::TEXT, nullable: true)]
    private ?string $encryptedSecretsJson;

    /**
     * @var array<string, bool>
     */
    #[ORM\Column(name: 'triggers_json', type: Types::JSON)]
    private array $triggersJson;

    #[ORM\Column(name: 'last_test_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $lastTestAt = null;

    #[ORM\Column(name: 'last_test_succeeded', type: Types::BOOLEAN, nullable: true)]
    private ?bool $lastTestSucceeded = null;

    #[ORM\Column(name: 'last_test_error', type: Types::STRING, length: 500, nullable: true)]
    private ?string $lastTestError = null;

    #[ORM\Column(name: 'rate_limit_per_run', type: Types::INTEGER, options: ['default' => self::DEFAULT_RATE_LIMIT_PER_RUN])]
    private int $rateLimitPerRun = self::DEFAULT_RATE_LIMIT_PER_RUN;

    #[ORM\Column(name: 'rate_limit_per_hour', type: Types::INTEGER, options: ['default' => self::DEFAULT_RATE_LIMIT_PER_HOUR])]
    private int $rateLimitPerHour = self::DEFAULT_RATE_LIMIT_PER_HOUR;

    #[ORM\Column(name: 'rate_limit_per_day', type: Types::INTEGER, options: ['default' => self::DEFAULT_RATE_LIMIT_PER_DAY])]
    private int $rateLimitPerDay = self::DEFAULT_RATE_LIMIT_PER_DAY;

    #[ORM\Column(name: 'custom_cron_enabled', type: Types::BOOLEAN, options: ['default' => false])]
    private bool $customCronEnabled = false;

    #[ORM\Column(name: 'custom_cron_secret_encrypted', type: Types::TEXT, nullable: true)]
    private ?string $customCronSecretEncrypted = null;

    #[ORM\Column(name: 'custom_cron_last_run_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $customCronLastRunAt = null;

    #[ORM\Column(name: 'updated_by_display_name', type: Types::STRING, length: 120, nullable: true)]
    private ?string $updatedByDisplayName;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    public function __construct(
        string $id,
        MailScopeType $scopeType,
        ?string $scopeTargetId,
        bool $isActive,
        bool $globalFallbackAllowed,
        MailDriverType $driver,
        string $fromEmail,
        string $fromName,
        ?string $replyToEmail,
        MailTransportSettings $settings,
        ?string $encryptedSecretsJson,
        MailTriggerSettings $triggers,
        ?string $updatedByDisplayName,
        \DateTimeImmutable $now,
        int $rateLimitPerRun = self::DEFAULT_RATE_LIMIT_PER_RUN,
        int $rateLimitPerHour = self::DEFAULT_RATE_LIMIT_PER_HOUR,
        int $rateLimitPerDay = self::DEFAULT_RATE_LIMIT_PER_DAY,
        bool $customCronEnabled = false,
        ?string $customCronSecretEncrypted = null,
    ) {
        $this->id = $id;
        $this->scopeType = $scopeType;
        $this->scopeTargetId = $scopeTargetId !== null && trim($scopeTargetId) !== '' ? trim($scopeTargetId) : null;
        $this->scopeKey = MailScopeType::buildScopeKey($scopeType, $this->scopeTargetId);
        $this->isActive = $isActive;
        $this->globalFallbackAllowed = $globalFallbackAllowed;
        $this->driver = $driver;
        $this->fromEmail = mb_substr(trim($fromEmail), 0, 180);
        $this->fromName = mb_substr(trim($fromName), 0, 120);
        $trimmedReplyTo = $replyToEmail !== null ? trim($replyToEmail) : '';
        $this->replyToEmail = $trimmedReplyTo !== '' ? mb_substr($trimmedReplyTo, 0, 180) : null;
        $this->settingsJson = $settings->toArray();
        $this->encryptedSecretsJson = $encryptedSecretsJson;
        $this->triggersJson = $triggers->toArray();
        $this->rateLimitPerRun = $rateLimitPerRun;
        $this->rateLimitPerHour = $rateLimitPerHour;
        $this->rateLimitPerDay = $rateLimitPerDay;
        $this->customCronEnabled = $scopeType !== MailScopeType::GlobalFallback && $customCronEnabled;
        $this->customCronSecretEncrypted = $scopeType !== MailScopeType::GlobalFallback ? $customCronSecretEncrypted : null;
        $this->updatedByDisplayName = $updatedByDisplayName !== null && trim($updatedByDisplayName) !== ''
            ? mb_substr(trim($updatedByDisplayName), 0, 120)
            : null;
        $this->createdAt = $now;
        $this->updatedAt = $now;
    }

    /**
     * Never serialize encrypted secrets into session/cache payloads.
     *
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        return [
            'id' => $this->id,
            'scopeKey' => $this->scopeKey,
            'scopeType' => $this->scopeType,
            'scopeTargetId' => $this->scopeTargetId,
            'isActive' => $this->isActive,
            'globalFallbackAllowed' => $this->globalFallbackAllowed,
            'driver' => $this->driver,
            'fromEmail' => $this->fromEmail,
            'fromName' => $this->fromName,
            'replyToEmail' => $this->replyToEmail,
            'settingsJson' => $this->settingsJson,
            'encryptedSecretsJson' => null,
            'triggersJson' => $this->triggersJson,
            'lastTestAt' => $this->lastTestAt,
            'lastTestSucceeded' => $this->lastTestSucceeded,
            'lastTestError' => $this->lastTestError,
            'rateLimitPerRun' => $this->rateLimitPerRun,
            'rateLimitPerHour' => $this->rateLimitPerHour,
            'rateLimitPerDay' => $this->rateLimitPerDay,
            'customCronEnabled' => $this->customCronEnabled,
            'customCronSecretEncrypted' => null,
            'customCronLastRunAt' => $this->customCronLastRunAt,
            'updatedByDisplayName' => $this->updatedByDisplayName,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
        ];
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getScopeKey(): string
    {
        return $this->scopeKey;
    }

    public function getScopeType(): MailScopeType
    {
        return $this->scopeType;
    }

    public function getScopeTargetId(): ?string
    {
        return $this->scopeTargetId;
    }

    public function isActive(): bool
    {
        return $this->isActive;
    }

    public function isGlobalFallbackAllowed(): bool
    {
        return $this->globalFallbackAllowed;
    }

    public function getDriver(): MailDriverType
    {
        return $this->driver;
    }

    public function getFromEmail(): string
    {
        return $this->fromEmail;
    }

    public function getFromName(): string
    {
        return $this->fromName;
    }

    public function getReplyToEmail(): ?string
    {
        return $this->replyToEmail;
    }

    public function getTransportSettings(): MailTransportSettings
    {
        return MailTransportSettings::fromArray($this->settingsJson);
    }

    public function getEncryptedSecretsJson(): ?string
    {
        return $this->encryptedSecretsJson;
    }

    public function getTriggerSettings(): MailTriggerSettings
    {
        return MailTriggerSettings::fromArray($this->triggersJson);
    }

    public function getLastTestAt(): ?\DateTimeImmutable
    {
        return $this->lastTestAt;
    }

    public function getLastTestSucceeded(): ?bool
    {
        return $this->lastTestSucceeded;
    }

    public function getLastTestError(): ?string
    {
        return $this->lastTestError;
    }

    public function getRateLimitPerRun(): int
    {
        return $this->rateLimitPerRun;
    }

    public function getRateLimitPerHour(): int
    {
        return $this->rateLimitPerHour;
    }

    public function getRateLimitPerDay(): int
    {
        return $this->rateLimitPerDay;
    }

    public function isCustomCronEnabled(): bool
    {
        return $this->scopeType !== MailScopeType::GlobalFallback && $this->customCronEnabled;
    }

    public function getCustomCronSecretEncrypted(): ?string
    {
        return $this->customCronSecretEncrypted;
    }

    public function hasCustomCronSecret(): bool
    {
        return $this->customCronSecretEncrypted !== null && $this->customCronSecretEncrypted !== '';
    }

    public function getCustomCronLastRunAt(): ?\DateTimeImmutable
    {
        return $this->customCronLastRunAt;
    }

    public function getUpdatedByDisplayName(): ?string
    {
        return $this->updatedByDisplayName;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function toSnapshot(): MailConfigurationSnapshot
    {
        return new MailConfigurationSnapshot(
            scopeType: $this->scopeType,
            scopeTargetId: $this->scopeTargetId,
            isActive: $this->isActive,
            globalFallbackAllowed: $this->globalFallbackAllowed,
            driver: $this->driver,
            fromEmail: $this->fromEmail,
            fromName: $this->fromName,
            replyToEmail: $this->replyToEmail,
            settings: $this->getTransportSettings(),
            triggers: $this->getTriggerSettings(),
        );
    }

    public function updateConfiguration(
        bool $isActive,
        MailDriverType $driver,
        string $fromEmail,
        string $fromName,
        ?string $replyToEmail,
        MailTransportSettings $settings,
        ?string $encryptedSecretsJson,
        MailTriggerSettings $triggers,
        ?string $updatedByDisplayName,
        \DateTimeImmutable $now,
        ?int $rateLimitPerRun = null,
        ?int $rateLimitPerHour = null,
        ?int $rateLimitPerDay = null,
        ?bool $customCronEnabled = null,
        ?string $customCronSecretEncrypted = null,
        bool $updateCustomCronSecret = false,
    ): void {
        $this->isActive = $isActive;
        $this->driver = $driver;
        $this->fromEmail = mb_substr(trim($fromEmail), 0, 180);
        $this->fromName = mb_substr(trim($fromName), 0, 120);
        $trimmedReplyTo = $replyToEmail !== null ? trim($replyToEmail) : '';
        $this->replyToEmail = $trimmedReplyTo !== '' ? mb_substr($trimmedReplyTo, 0, 180) : null;
        $this->settingsJson = $settings->toArray();
        $this->encryptedSecretsJson = $encryptedSecretsJson;
        $this->triggersJson = $triggers->toArray();

        if ($rateLimitPerRun !== null) {
            $this->rateLimitPerRun = $rateLimitPerRun;
        }
        if ($rateLimitPerHour !== null) {
            $this->rateLimitPerHour = $rateLimitPerHour;
        }
        if ($rateLimitPerDay !== null) {
            $this->rateLimitPerDay = $rateLimitPerDay;
        }
        if ($this->scopeType === MailScopeType::GlobalFallback) {
            $this->customCronEnabled = false;
            $this->customCronSecretEncrypted = null;
            $this->customCronLastRunAt = null;
        } else {
            if ($customCronEnabled !== null) {
                $this->customCronEnabled = $customCronEnabled;
            }
            if ($updateCustomCronSecret) {
                $this->customCronSecretEncrypted = $customCronSecretEncrypted;
            }
        }

        $this->updatedByDisplayName = $updatedByDisplayName !== null && trim($updatedByDisplayName) !== ''
            ? mb_substr(trim($updatedByDisplayName), 0, 120)
            : null;
        $this->updatedAt = $now;
    }

    public function recordCustomCronRun(\DateTimeImmutable $now): void
    {
        $this->customCronLastRunAt = $now;
        $this->updatedAt = $now;
    }

    public function updateGlobalFallbackAllowed(
        bool $allowed,
        ?string $updatedByDisplayName,
        \DateTimeImmutable $now,
    ): void {
        $this->globalFallbackAllowed = $allowed;
        $this->updatedByDisplayName = $updatedByDisplayName !== null && trim($updatedByDisplayName) !== ''
            ? mb_substr(trim($updatedByDisplayName), 0, 120)
            : null;
        $this->updatedAt = $now;
    }

    public function replaceEncryptedSecretsJson(string $newEncryptedSecretsJson, \DateTimeImmutable $now): void
    {
        $this->encryptedSecretsJson = $newEncryptedSecretsJson;
        $this->updatedAt = $now;
    }

    public function recordTestResult(
        bool $succeeded,
        ?string $sanitizedError,
        \DateTimeImmutable $now,
    ): void {
        $this->lastTestAt = $now;
        $this->lastTestSucceeded = $succeeded;
        $trimmedError = $sanitizedError !== null ? trim($sanitizedError) : '';
        $this->lastTestError = $succeeded || $trimmedError === '' ? null : mb_substr($trimmedError, 0, 500);
        $this->updatedAt = $now;
    }
}
