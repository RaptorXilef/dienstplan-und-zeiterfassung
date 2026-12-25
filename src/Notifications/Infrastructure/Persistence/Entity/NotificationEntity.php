<?php

declare(strict_types=1);

namespace App\Notifications\Infrastructure\Persistence\Entity;

use App\Contracts\Notifications\NotificationType;
use App\Contracts\Security\EncryptedField;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\UserId;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'user_notifications')]
#[ORM\Index(name: 'idx_user_notifications_recipient_read_created', columns: ['recipient_user_id', 'is_read', 'created_at'])]
#[ORM\Index(name: 'idx_user_notifications_ref', columns: ['reference_type', 'reference_id', 'is_read'])]
class NotificationEntity
{
    #[ORM\Id]
    #[ORM\Column(type: Types::STRING, length: 36)]
    private string $id;

    #[ORM\Column(name: 'recipient_user_id', type: Types::STRING, length: 36)]
    private string $recipientUserId;

    #[ORM\Column(name: 'facility_id', type: Types::STRING, length: 36, nullable: true)]
    private ?string $facilityId;

    #[ORM\Column(name: 'type', type: Types::STRING, length: 64, enumType: NotificationType::class)]
    private NotificationType $type;

    #[ORM\Column(name: 'title', type: Types::TEXT)]
    #[EncryptedField]
    private string $title;

    #[ORM\Column(name: 'body', type: Types::TEXT)]
    #[EncryptedField]
    private string $body;

    #[ORM\Column(name: 'action_url', type: Types::STRING, length: 255, nullable: true)]
    private ?string $actionUrl;

    #[ORM\Column(name: 'reference_type', type: Types::STRING, length: 32, nullable: true)]
    private ?string $referenceType;

    #[ORM\Column(name: 'reference_id', type: Types::STRING, length: 36, nullable: true)]
    private ?string $referenceId;

    #[ORM\Column(name: 'is_read', type: Types::BOOLEAN, options: ['default' => false])]
    private bool $isRead = false;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'read_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $readAt = null;

    public function __construct(
        string $id,
        UserId $recipientUserId,
        ?FacilityId $facilityId,
        NotificationType $type,
        string $title,
        string $body,
        ?string $actionUrl,
        \DateTimeImmutable $createdAt,
        ?string $referenceType = null,
        ?string $referenceId = null,
    ) {
        $this->id = $id;
        $this->recipientUserId = $recipientUserId->toString();
        $this->facilityId = $facilityId?->toString();
        $this->type = $type;
        $this->title = mb_substr(trim($title), 0, 200);
        $this->body = trim($body);
        $trimmedUrl = $actionUrl !== null ? trim($actionUrl) : null;
        $this->actionUrl = ($trimmedUrl === null || $trimmedUrl === '') ? null : mb_substr($trimmedUrl, 0, 255);
        $trimmedRefType = $referenceType !== null ? trim($referenceType) : null;
        $this->referenceType = ($trimmedRefType === null || $trimmedRefType === '') ? null : mb_substr($trimmedRefType, 0, 32);
        $trimmedRefId = $referenceId !== null ? trim($referenceId) : null;
        $this->referenceId = ($trimmedRefId === null || $trimmedRefId === '') ? null : mb_substr($trimmedRefId, 0, 36);
        $this->createdAt = $createdAt;
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getRecipientUserId(): UserId
    {
        return UserId::fromString($this->recipientUserId);
    }

    public function getRecipientUserIdString(): string
    {
        return $this->recipientUserId;
    }

    public function getFacilityId(): ?FacilityId
    {
        return $this->facilityId !== null ? FacilityId::fromString($this->facilityId) : null;
    }

    public function getType(): NotificationType
    {
        return $this->type;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function getBody(): string
    {
        return $this->body;
    }

    public function getActionUrl(): ?string
    {
        return $this->actionUrl;
    }

    public function getReferenceType(): ?string
    {
        return $this->referenceType;
    }

    public function getReferenceId(): ?string
    {
        return $this->referenceId;
    }

    public function isRead(): bool
    {
        return $this->isRead;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getReadAt(): ?\DateTimeImmutable
    {
        return $this->readAt;
    }

    public function markRead(\DateTimeImmutable $now): void
    {
        if ($this->isRead) {
            return;
        }

        $this->isRead = true;
        $this->readAt = $now;
    }
}
