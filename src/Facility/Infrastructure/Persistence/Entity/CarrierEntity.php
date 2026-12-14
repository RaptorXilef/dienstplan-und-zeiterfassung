<?php

declare(strict_types=1);

namespace App\Facility\Infrastructure\Persistence\Entity;

use App\SharedKernel\Domain\CarrierId;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'carriers')]
#[ORM\UniqueConstraint(name: 'uniq_carriers_short_code', columns: ['short_code'])]
class CarrierEntity
{
    #[ORM\Id]
    #[ORM\Column(type: Types::STRING, length: 36)]
    private string $id;

    #[ORM\Column(type: Types::STRING, length: 160)]
    private string $name;

    #[ORM\Column(name: 'short_code', type: Types::STRING, length: 20, nullable: true)]
    private ?string $shortCode = null;

    #[ORM\Column(name: 'login_domain_suffix', type: Types::STRING, length: 16, nullable: true)]
    private ?string $loginDomainSuffix = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    public function __construct(
        CarrierId $id,
        string $name,
        ?\DateTimeImmutable $now = null,
        ?string $shortCode = null,
        ?string $loginDomainSuffix = null,
    ) {
        $this->id = $id->toString();
        $timestamp = $now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $this->createdAt = $timestamp;
        $this->updatedAt = $timestamp;
        $this->updateDetails($name, $shortCode, $loginDomainSuffix, $timestamp);
    }

    public function getId(): CarrierId
    {
        return CarrierId::fromString($this->id);
    }

    public function getIdString(): string
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getShortCode(): ?string
    {
        return $this->shortCode;
    }

    public function getLoginDomainSuffix(): ?string
    {
        return $this->loginDomainSuffix;
    }

    public function getLoginDomain(): ?string
    {
        if ($this->shortCode === null) {
            return null;
        }

        return sprintf('%s.%s', $this->shortCode, $this->loginDomainSuffix ?? 'de');
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function rename(string $name, ?\DateTimeImmutable $now = null): void
    {
        $this->updateDetails($name, $this->shortCode, $this->loginDomainSuffix, $now);
    }

    public function updateDetails(
        string $name,
        ?string $shortCode = null,
        ?string $loginDomainSuffix = null,
        ?\DateTimeImmutable $now = null,
    ): void {
        $trimmed = trim($name);
        if ($trimmed === '' || mb_strlen($trimmed) > 160) {
            throw new \InvalidArgumentException('Carrier name must be between 1 and 160 characters.');
        }

        $normalizedShortCode = self::normalizeShortCode($shortCode);
        $normalizedSuffix = self::normalizeLoginDomainSuffix($loginDomainSuffix, $normalizedShortCode);

        $this->name = $trimmed;
        $this->shortCode = $normalizedShortCode;
        $this->loginDomainSuffix = $normalizedSuffix;
        $this->updatedAt = $now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    public static function normalizeShortCode(?string $shortCode): ?string
    {
        if ($shortCode === null) {
            return null;
        }

        $normalized = strtolower(trim($shortCode));
        if ($normalized === '') {
            return null;
        }

        if (mb_strlen($normalized) < 2 || mb_strlen($normalized) > 20 || preg_match('/^[a-z0-9](?:[a-z0-9-]{0,18}[a-z0-9])?$/', $normalized) !== 1) {
            throw new \InvalidArgumentException('Traegerkuerzel muss 2 bis 20 Zeichen lang sein und darf nur Kleinbuchstaben, Ziffern und Bindestriche enthalten.');
        }

        return $normalized;
    }

    public static function normalizeLoginDomainSuffix(?string $suffix, ?string $normalizedShortCode): ?string
    {
        if ($suffix === null) {
            return $normalizedShortCode !== null ? 'de' : null;
        }

        $normalized = ltrim(strtolower(trim($suffix)), '.');
        if ($normalized === '') {
            return $normalizedShortCode !== null ? 'de' : null;
        }

        if (preg_match('/^[a-z]{2,10}$/', $normalized) !== 1) {
            throw new \InvalidArgumentException('Domain-Endung muss aus 2 bis 10 Buchstaben bestehen (z. B. "de", "org", "local").');
        }

        return $normalized;
    }
}
