<?php

declare(strict_types=1);

namespace App\Identity\Application\Audit;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\SecurityAuditRecorderInterface;
use App\Identity\Application\Port\SecurityAuditLogRepositoryInterface;
use App\Identity\Domain\SecurityAuditAction;
use App\Identity\Infrastructure\Persistence\Entity\SecurityAuditLogEntity;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\IdGeneratorInterface;

final readonly class SecurityAuditLogger implements SecurityAuditRecorderInterface
{
    public function __construct(
        private SecurityAuditLogRepositoryInterface $auditLogRepository,
        private IdGeneratorInterface $idGenerator,
        private ?ClockInterface $clock = null,
    ) {
    }

    /**
     * @param array<string, mixed> $metadata
     */
    public function record(
        ?AuthenticatedActorInterface $actor,
        SecurityAuditAction $action,
        string $targetType,
        ?string $targetId,
        array $metadata = [],
    ): SecurityAuditLogEntity {
        $entry = new SecurityAuditLogEntity(
            id: $this->idGenerator->generateUuidV7(),
            occurredAt: $this->clock !== null ? $this->clock->now() : new \DateTimeImmutable('now'),
            actorUserId: $actor?->getActorUserId()->toString(),
            actorEmail: $actor?->getEmail(),
            action: $action->value,
            targetType: $targetType,
            targetId: $targetId,
            metadata: $metadata,
        );

        $this->auditLogRepository->save($entry);

        return $entry;
    }

    /**
     * @param array<string, mixed> $metadata
     */
    public function recordAuditEvent(
        ?AuthenticatedActorInterface $actor,
        string $action,
        string $targetType,
        ?string $targetId,
        array $metadata = [],
    ): void {
        $this->record(
            actor: $actor,
            action: SecurityAuditAction::from($action),
            targetType: $targetType,
            targetId: $targetId,
            metadata: $metadata,
        );
    }
}
