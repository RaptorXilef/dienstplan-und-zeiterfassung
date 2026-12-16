<?php

declare(strict_types=1);

namespace App\Contracts\Security;

interface SecurityAuditRecorderInterface
{
    /**
     * @param array<string, mixed> $metadata
     */
    public function recordAuditEvent(
        ?AuthenticatedActorInterface $actor,
        string $action,
        string $targetType,
        ?string $targetId,
        array $metadata = [],
    ): void;
}
