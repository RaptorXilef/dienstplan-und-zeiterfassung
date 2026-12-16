<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Persistence\Entity;

use App\SharedKernel\Domain\UserId;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'password_reset_tokens')]
#[ORM\UniqueConstraint(name: 'uniq_password_reset_token_hash', columns: ['token_hash'])]
#[ORM\Index(name: 'idx_password_reset_user_id', columns: ['user_id'])]
class PasswordResetTokenEntity
{
    #[ORM\Id]
    #[ORM\Column(type: Types::STRING, length: 36)]
    private string $id;

    #[ORM\Column(name: 'user_id', type: Types::STRING, length: 36, options: ['fixed' => true])]
    private string $userId;

    #[ORM\Column(name: 'token_hash', type: Types::STRING, length: 64, options: ['fixed' => true])]
    private string $tokenHash;

    #[ORM\Column(name: 'expires_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $expiresAt;

    #[ORM\Column(name: 'used_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $usedAt = null;

    #[ORM\Column(name: 'requested_from_ip', type: Types::STRING, length: 45, nullable: true)]
    private ?string $requestedFromIp = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    public function __construct(
        string $id,
        UserId $userId,
        string $tokenHash,
        \DateTimeImmutable $expiresAt,
        \DateTimeImmutable $createdAt,
        ?string $requestedFromIp = null,
    ) {
        $trimmedId = trim($id);
        $trimmedHash = strtolower(trim($tokenHash));

        if ($trimmedId === '') {
            throw new \InvalidArgumentException('Password reset token ID must not be empty.');
        }

        if (preg_match('/^[0-9a-f]{64}$/', $trimmedHash) !== 1) {
            throw new \InvalidArgumentException('Password reset token hash must be a 64-character SHA-256 hex digest.');
        }

        $trimmedIp = $requestedFromIp !== null ? trim($requestedFromIp) : null;
        if ($trimmedIp === '') {
            $trimmedIp = null;
        }
        if ($trimmedIp !== null && strlen($trimmedIp) > 45) {
            $trimmedIp = substr($trimmedIp, 0, 45);
        }

        $utc = new \DateTimeZone('UTC');
        $this->id = $trimmedId;
        $this->userId = $userId->toString();
        $this->tokenHash = $trimmedHash;
        $this->expiresAt = $expiresAt->setTimezone($utc);
        $this->createdAt = $createdAt->setTimezone($utc);
        $this->requestedFromIp = $trimmedIp;
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getUserId(): UserId
    {
        return UserId::fromString($this->userId);
    }

    public function getUserIdString(): string
    {
        return $this->userId;
    }

    public function getTokenHash(): string
    {
        return $this->tokenHash;
    }

    public function getExpiresAt(): \DateTimeImmutable
    {
        return self::asUtc($this->expiresAt);
    }

    public function getUsedAt(): ?\DateTimeImmutable
    {
        return $this->usedAt !== null ? self::asUtc($this->usedAt) : null;
    }

    public function isUsed(): bool
    {
        return $this->usedAt !== null;
    }

    public function getRequestedFromIp(): ?string
    {
        return $this->requestedFromIp;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return self::asUtc($this->createdAt);
    }

    public function markUsed(\DateTimeImmutable $usedAt): void
    {
        if ($this->usedAt === null) {
            $this->usedAt = $usedAt->setTimezone(new \DateTimeZone('UTC'));
        }
    }

    private static function asUtc(\DateTimeImmutable $value): \DateTimeImmutable
    {
        return new \DateTimeImmutable($value->format('Y-m-d H:i:s'), new \DateTimeZone('UTC'));
    }
}
