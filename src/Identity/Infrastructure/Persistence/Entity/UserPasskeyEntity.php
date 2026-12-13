<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Persistence\Entity;

use App\SharedKernel\Domain\UserId;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'user_passkeys')]
#[ORM\Index(name: 'idx_user_passkeys_user_id', columns: ['user_id'])]
#[ORM\UniqueConstraint(name: 'uniq_user_passkeys_credential_id_hash', columns: ['credential_id_hash'])]
class UserPasskeyEntity
{
    #[ORM\Id]
    #[ORM\Column(type: Types::STRING, length: 36)]
    private string $id;

    #[ORM\Column(name: 'user_id', type: Types::STRING, length: 36)]
    private string $userId;

    #[ORM\Column(name: 'credential_id_hash', type: Types::STRING, length: 64, unique: true)]
    private string $credentialIdHash;

    #[ORM\Column(name: 'credential_id', type: Types::TEXT)]
    private string $credentialId;

    #[ORM\Column(name: 'public_key_credential_source_json', type: Types::TEXT)]
    private string $publicKeyCredentialSourceJson;

    #[ORM\Column(name: 'label', type: Types::STRING, length: 100)]
    private string $label;

    #[ORM\Column(name: 'sign_count', type: Types::INTEGER)]
    private int $signCount;

    /**
     * @var list<string>
     */
    #[ORM\Column(name: 'transports', type: Types::JSON)]
    private array $transports = [];

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'last_used_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $lastUsedAt = null;

    /**
     * @param list<string> $transports
     */
    public function __construct(
        string $id,
        UserId $userId,
        string $credentialId,
        string $publicKeyCredentialSourceJson,
        string $label,
        int $signCount,
        array $transports = [],
        ?\DateTimeImmutable $createdAt = null,
    ) {
        $trimmedId = trim($id);
        $trimmedCredentialId = trim($credentialId);
        $trimmedSource = trim($publicKeyCredentialSourceJson);

        if ($trimmedId === '') {
            throw new \InvalidArgumentException('Passkey ID must not be empty.');
        }

        if ($trimmedCredentialId === '') {
            throw new \InvalidArgumentException('Credential ID must not be empty.');
        }

        if ($trimmedSource === '') {
            throw new \InvalidArgumentException('PublicKeyCredentialSource JSON must not be empty.');
        }

        if ($signCount < 0) {
            throw new \InvalidArgumentException('Sign count must not be negative.');
        }

        $this->id = $trimmedId;
        $this->userId = $userId->toString();
        $this->credentialId = $trimmedCredentialId;
        $this->credentialIdHash = self::hashCredentialId($trimmedCredentialId);
        $this->publicKeyCredentialSourceJson = $trimmedSource;
        $this->rename($label);
        $this->signCount = $signCount;
        $this->transports = array_values(array_unique(array_filter(
            array_map(static fn (string $t): string => trim($t), $transports),
            static fn (string $t): bool => $t !== '',
        )));
        $this->createdAt = $createdAt ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    public static function hashCredentialId(string $base64UrlCredentialId): string
    {
        return hash('sha256', trim($base64UrlCredentialId));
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

    public function getCredentialIdHash(): string
    {
        return $this->credentialIdHash;
    }

    public function getCredentialId(): string
    {
        return $this->credentialId;
    }

    public function getPublicKeyCredentialSourceJson(): string
    {
        return $this->publicKeyCredentialSourceJson;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function getSignCount(): int
    {
        return $this->signCount;
    }

    /**
     * @return list<string>
     */
    public function getTransports(): array
    {
        return $this->transports;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getLastUsedAt(): ?\DateTimeImmutable
    {
        return $this->lastUsedAt;
    }

    public function rename(string $label): void
    {
        $trimmed = trim($label);
        if ($trimmed === '') {
            $trimmed = 'Passkey';
        }

        if (mb_strlen($trimmed) > 100) {
            throw new \InvalidArgumentException('Passkey label must not exceed 100 characters.');
        }

        $this->label = $trimmed;
    }

    public function updateUsage(string $publicKeyCredentialSourceJson, int $signCount, \DateTimeImmutable $usedAt): void
    {
        if (trim($publicKeyCredentialSourceJson) === '') {
            throw new \InvalidArgumentException('PublicKeyCredentialSource JSON must not be empty.');
        }

        if ($signCount < 0) {
            throw new \InvalidArgumentException('Sign count must not be negative.');
        }

        $this->publicKeyCredentialSourceJson = $publicKeyCredentialSourceJson;
        $this->signCount = $signCount;
        $this->lastUsedAt = $usedAt;
    }
}
