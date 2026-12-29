<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Persistence\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'security_audit_logs')]
#[ORM\Index(name: 'idx_audit_log_occurred_at', columns: ['occurred_at'])]
#[ORM\Index(name: 'idx_audit_log_action', columns: ['action'])]
#[ORM\Index(name: 'idx_audit_log_target', columns: ['target_type', 'target_id'])]
#[ORM\Index(name: 'idx_audit_log_actor_occurred', columns: ['actor_user_id', 'occurred_at'])]
class SecurityAuditLogEntity
{
    #[ORM\Id]
    #[ORM\Column(type: Types::STRING, length: 36)]
    private string $id;

    #[ORM\Column(name: 'occurred_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $occurredAt;

    #[ORM\Column(name: 'actor_user_id', type: Types::STRING, length: 36, nullable: true)]
    private ?string $actorUserId;

    #[ORM\Column(name: 'actor_email', type: Types::STRING, length: 180, nullable: true)]
    private ?string $actorEmail;

    #[ORM\Column(type: Types::STRING, length: 80)]
    private string $action;

    #[ORM\Column(name: 'target_type', type: Types::STRING, length: 64)]
    private string $targetType;

    #[ORM\Column(name: 'target_id', type: Types::STRING, length: 64, nullable: true)]
    private ?string $targetId;

    /**
     * @var array<string, mixed>
     */
    #[ORM\Column(type: Types::JSON)]
    private array $metadata;

    /**
     * @param array<string, mixed> $metadata
     */
    public function __construct(
        string $id,
        \DateTimeImmutable $occurredAt,
        ?string $actorUserId,
        ?string $actorEmail,
        string $action,
        string $targetType,
        ?string $targetId,
        array $metadata = [],
    ) {
        $this->id = $id;
        $this->occurredAt = $occurredAt;
        $this->actorUserId = $actorUserId;
        $this->actorEmail = $actorEmail;
        $this->action = $action;
        $this->targetType = $targetType;
        $this->targetId = $targetId;
        $this->metadata = $metadata;
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getOccurredAt(): \DateTimeImmutable
    {
        return $this->occurredAt;
    }

    public function getActorUserId(): ?string
    {
        return $this->actorUserId;
    }

    public function getActorEmail(): ?string
    {
        return $this->actorEmail;
    }

    public function getAction(): string
    {
        return $this->action;
    }

    public function getTargetType(): string
    {
        return $this->targetType;
    }

    public function getTargetId(): ?string
    {
        return $this->targetId;
    }

    /**
     * @return array<string, mixed>
     */
    public function getMetadata(): array
    {
        return $this->metadata;
    }
}
