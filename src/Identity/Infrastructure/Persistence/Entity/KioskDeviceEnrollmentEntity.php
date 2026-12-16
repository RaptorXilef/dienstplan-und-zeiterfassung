<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Persistence\Entity;

use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\UserId;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'kiosk_device_enrollments')]
#[ORM\UniqueConstraint(name: 'uniq_kiosk_device_facility_user', columns: ['device_token_hash', 'facility_id', 'user_id'])]
#[ORM\Index(name: 'idx_kiosk_device_facility', columns: ['device_token_hash', 'facility_id'])]
#[ORM\Index(name: 'idx_kiosk_device_user', columns: ['user_id'])]
class KioskDeviceEnrollmentEntity
{
    #[ORM\Id]
    #[ORM\Column(type: Types::STRING, length: 36)]
    private string $id;

    #[ORM\Column(name: 'device_token_hash', type: Types::STRING, length: 64, options: ['fixed' => true])]
    private string $deviceTokenHash;

    #[ORM\Column(name: 'facility_id', type: Types::STRING, length: 36, options: ['fixed' => true])]
    private string $facilityId;

    #[ORM\Column(name: 'user_id', type: Types::STRING, length: 36, options: ['fixed' => true])]
    private string $userId;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'last_used_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $lastUsedAt = null;

    #[ORM\Column(name: 'expires_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $expiresAt = null;

    public function __construct(
        string $id,
        string $deviceTokenHash,
        FacilityId $facilityId,
        UserId $userId,
        \DateTimeImmutable $createdAt,
        ?\DateTimeImmutable $expiresAt = null,
        ?\DateTimeImmutable $lastUsedAt = null,
    ) {
        $trimmedId = trim($id);
        $trimmedHash = strtolower(trim($deviceTokenHash));

        if ($trimmedId === '') {
            throw new \InvalidArgumentException('Enrollment ID must not be empty.');
        }

        if (preg_match('/^[a-f0-9]{64}$/', $trimmedHash) !== 1) {
            throw new \InvalidArgumentException('Device token hash must be a 64-character SHA-256 hex digest.');
        }

        $utc = new \DateTimeZone('UTC');
        $this->id = $trimmedId;
        $this->deviceTokenHash = $trimmedHash;
        $this->facilityId = $facilityId->toString();
        $this->userId = $userId->toString();
        $this->createdAt = $createdAt->setTimezone($utc);
        $this->lastUsedAt = $lastUsedAt?->setTimezone($utc);
        $this->expiresAt = $expiresAt?->setTimezone($utc);
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getDeviceTokenHash(): string
    {
        return $this->deviceTokenHash;
    }

    public function getFacilityId(): FacilityId
    {
        return FacilityId::fromString($this->facilityId);
    }

    public function getFacilityIdString(): string
    {
        return $this->facilityId;
    }

    public function getUserId(): UserId
    {
        return UserId::fromString($this->userId);
    }

    public function getUserIdString(): string
    {
        return $this->userId;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return self::asUtc($this->createdAt);
    }

    public function getLastUsedAt(): ?\DateTimeImmutable
    {
        return $this->lastUsedAt !== null ? self::asUtc($this->lastUsedAt) : null;
    }

    public function getExpiresAt(): ?\DateTimeImmutable
    {
        return $this->expiresAt !== null ? self::asUtc($this->expiresAt) : null;
    }

    public function touchLastUsedAt(\DateTimeImmutable $usedAt, ?\DateTimeImmutable $newExpiresAt): void
    {
        $utc = new \DateTimeZone('UTC');
        $this->lastUsedAt = $usedAt->setTimezone($utc);
        $this->expiresAt = $newExpiresAt?->setTimezone($utc);
    }

    public function refreshExpiration(?\DateTimeImmutable $newExpiresAt): void
    {
        $this->expiresAt = $newExpiresAt?->setTimezone(new \DateTimeZone('UTC'));
    }

    private static function asUtc(\DateTimeImmutable $value): \DateTimeImmutable
    {
        return new \DateTimeImmutable($value->format('Y-m-d H:i:s'), new \DateTimeZone('UTC'));
    }
}
