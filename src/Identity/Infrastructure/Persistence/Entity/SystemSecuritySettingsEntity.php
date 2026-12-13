<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Persistence\Entity;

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

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    public function __construct(
        ?TotpConfig $defaultTotpConfig = null,
        bool $allowUserTotpOverride = true,
        ?\DateTimeImmutable $updatedAt = null,
    ) {
        $config = $defaultTotpConfig ?? TotpConfig::default();
        $this->id = self::SINGLETON_ID;
        $this->defaultTotpAlgorithm = $config->algorithm->value;
        $this->defaultTotpDigits = $config->digits;
        $this->defaultTotpPeriod = $config->period;
        $this->allowUserTotpOverride = $allowUserTotpOverride;
        $this->updatedAt = $updatedAt ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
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

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function update(
        TotpConfig $defaultTotpConfig,
        bool $allowUserTotpOverride,
        ?\DateTimeImmutable $updatedAt = null,
    ): void {
        $this->defaultTotpAlgorithm = $defaultTotpConfig->algorithm->value;
        $this->defaultTotpDigits = $defaultTotpConfig->digits;
        $this->defaultTotpPeriod = $defaultTotpConfig->period;
        $this->allowUserTotpOverride = $allowUserTotpOverride;
        $this->updatedAt = $updatedAt ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }
}
