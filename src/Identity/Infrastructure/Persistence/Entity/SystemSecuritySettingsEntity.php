<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Persistence\Entity;

use App\Contracts\Security\IdleTimeoutPolicy;
use App\Contracts\Security\IdleTimeoutSettingsDto;
use App\Identity\Domain\Security\TotpAlgorithm;
use App\Identity\Domain\Security\TotpConfig;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'system_security_settings')]
class SystemSecuritySettingsEntity
{
    public const string SINGLETON_ID = 'default';

    #[ORM\Id]
    #[ORM\Column(type: Types::STRING, length: 32)]
    private string $id;

    #[ORM\Column(name: 'default_totp_algorithm', type: Types::STRING, length: 16, options: ['default' => 'sha1'])]
    private string $defaultTotpAlgorithm;

    #[ORM\Column(name: 'default_totp_digits', type: Types::INTEGER, options: ['default' => 6])]
    private int $defaultTotpDigits;

    #[ORM\Column(name: 'default_totp_period', type: Types::INTEGER, options: ['default' => 30])]
    private int $defaultTotpPeriod;

    #[ORM\Column(name: 'allow_user_totp_override', type: Types::BOOLEAN, options: ['default' => true])]
    private bool $allowUserTotpOverride;

    #[ORM\Column(name: 'idle_timeout_min_seconds', type: Types::INTEGER, options: ['default' => IdleTimeoutPolicy::DEFAULT_MIN_SECONDS])]
    private int $idleTimeoutMinSeconds;

    #[ORM\Column(name: 'idle_timeout_max_seconds', type: Types::INTEGER, options: ['default' => IdleTimeoutPolicy::DEFAULT_MAX_SECONDS])]
    private int $idleTimeoutMaxSeconds;

    #[ORM\Column(name: 'idle_timeout_default_seconds', type: Types::INTEGER, options: ['default' => IdleTimeoutPolicy::DEFAULT_NORMAL_TIMEOUT_SECONDS])]
    private int $idleTimeoutDefaultSeconds;

    #[ORM\Column(name: 'kiosk_idle_timeout_default_seconds', type: Types::INTEGER, options: ['default' => IdleTimeoutPolicy::DEFAULT_KIOSK_TIMEOUT_SECONDS])]
    private int $kioskIdleTimeoutDefaultSeconds;

    #[ORM\Column(name: 'idle_warning_default_seconds', type: Types::INTEGER, options: ['default' => IdleTimeoutPolicy::DEFAULT_WARNING_SECONDS])]
    private int $idleWarningDefaultSeconds;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    public function __construct(
        ?TotpConfig $defaultTotpConfig = null,
        bool $allowUserTotpOverride = true,
        ?\DateTimeImmutable $updatedAt = null,
        ?IdleTimeoutSettingsDto $idleTimeoutSettings = null,
    ) {
        $config = $defaultTotpConfig ?? TotpConfig::default();
        $idleSettings = $idleTimeoutSettings ?? IdleTimeoutPolicy::defaultSettings();
        $validatedIdle = IdleTimeoutPolicy::assertValidGlobalSettings(
            minSeconds: $idleSettings->minSeconds,
            maxSeconds: $idleSettings->maxSeconds,
            normalDefaultSeconds: $idleSettings->normalDefaultSeconds,
            kioskDefaultSeconds: $idleSettings->kioskDefaultSeconds,
            warningDefaultSeconds: $idleSettings->warningDefaultSeconds,
        );

        $this->id = self::SINGLETON_ID;
        $this->defaultTotpAlgorithm = $config->algorithm->value;
        $this->defaultTotpDigits = $config->digits;
        $this->defaultTotpPeriod = $config->period;
        $this->allowUserTotpOverride = $allowUserTotpOverride;
        $this->idleTimeoutMinSeconds = $validatedIdle->minSeconds;
        $this->idleTimeoutMaxSeconds = $validatedIdle->maxSeconds;
        $this->idleTimeoutDefaultSeconds = $validatedIdle->normalDefaultSeconds;
        $this->kioskIdleTimeoutDefaultSeconds = $validatedIdle->kioskDefaultSeconds;
        $this->idleWarningDefaultSeconds = $validatedIdle->warningDefaultSeconds;
        $this->updatedAt = $updatedAt ?? new \DateTimeImmutable('now');
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getDefaultTotpConfig(): TotpConfig
    {
        $algorithm = TotpAlgorithm::tryFrom($this->defaultTotpAlgorithm) ?? TotpAlgorithm::Sha1;
        $digits = in_array($this->defaultTotpDigits, TotpConfig::ALLOWED_DIGITS, true) ? $this->defaultTotpDigits : 6;
        $period = in_array($this->defaultTotpPeriod, TotpConfig::ALLOWED_PERIODS, true) ? $this->defaultTotpPeriod : 30;

        return new TotpConfig($algorithm, $digits, $period);
    }

    public function getDefaultTotpAlgorithm(): TotpAlgorithm
    {
        return $this->getDefaultTotpConfig()->algorithm;
    }

    public function getDefaultTotpDigits(): int
    {
        return $this->getDefaultTotpConfig()->digits;
    }

    public function getDefaultTotpPeriod(): int
    {
        return $this->getDefaultTotpConfig()->period;
    }

    public function isAllowUserTotpOverride(): bool
    {
        return $this->allowUserTotpOverride;
    }

    public function getIdleTimeoutMinSeconds(): int
    {
        return $this->idleTimeoutMinSeconds;
    }

    public function getIdleTimeoutMaxSeconds(): int
    {
        return $this->idleTimeoutMaxSeconds;
    }

    public function getIdleTimeoutDefaultSeconds(): int
    {
        return $this->idleTimeoutDefaultSeconds;
    }

    public function getKioskIdleTimeoutDefaultSeconds(): int
    {
        return $this->kioskIdleTimeoutDefaultSeconds;
    }

    public function getIdleWarningDefaultSeconds(): int
    {
        return $this->idleWarningDefaultSeconds;
    }

    public function getIdleTimeoutSettings(): IdleTimeoutSettingsDto
    {
        $min = max(IdleTimeoutPolicy::MIN_ALLOWED_BOUND, min(IdleTimeoutPolicy::MAX_MIN_BOUND, $this->idleTimeoutMinSeconds));
        $max = max($min, min(IdleTimeoutPolicy::MAX_ALLOWED_BOUND, $this->idleTimeoutMaxSeconds));

        return new IdleTimeoutSettingsDto(
            minSeconds: $min,
            maxSeconds: $max,
            normalDefaultSeconds: IdleTimeoutPolicy::clampTimeout($this->idleTimeoutDefaultSeconds, $min, $max),
            kioskDefaultSeconds: IdleTimeoutPolicy::clampTimeout($this->kioskIdleTimeoutDefaultSeconds, $min, $max),
            warningDefaultSeconds: max(IdleTimeoutPolicy::WARNING_MIN_SECONDS, min(IdleTimeoutPolicy::WARNING_MAX_SECONDS, $this->idleWarningDefaultSeconds)),
        );
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function update(
        TotpConfig $defaultTotpConfig,
        bool $allowUserTotpOverride,
        ?\DateTimeImmutable $updatedAt = null,
        ?IdleTimeoutSettingsDto $idleTimeoutSettings = null,
    ): void {
        $this->defaultTotpAlgorithm = $defaultTotpConfig->algorithm->value;
        $this->defaultTotpDigits = $defaultTotpConfig->digits;
        $this->defaultTotpPeriod = $defaultTotpConfig->period;
        $this->allowUserTotpOverride = $allowUserTotpOverride;

        if ($idleTimeoutSettings !== null) {
            $validatedIdle = IdleTimeoutPolicy::assertValidGlobalSettings(
                minSeconds: $idleTimeoutSettings->minSeconds,
                maxSeconds: $idleTimeoutSettings->maxSeconds,
                normalDefaultSeconds: $idleTimeoutSettings->normalDefaultSeconds,
                kioskDefaultSeconds: $idleTimeoutSettings->kioskDefaultSeconds,
                warningDefaultSeconds: $idleTimeoutSettings->warningDefaultSeconds,
            );
            $this->idleTimeoutMinSeconds = $validatedIdle->minSeconds;
            $this->idleTimeoutMaxSeconds = $validatedIdle->maxSeconds;
            $this->idleTimeoutDefaultSeconds = $validatedIdle->normalDefaultSeconds;
            $this->kioskIdleTimeoutDefaultSeconds = $validatedIdle->kioskDefaultSeconds;
            $this->idleWarningDefaultSeconds = $validatedIdle->warningDefaultSeconds;
        }

        $this->updatedAt = $updatedAt ?? new \DateTimeImmutable('now');
    }
}
