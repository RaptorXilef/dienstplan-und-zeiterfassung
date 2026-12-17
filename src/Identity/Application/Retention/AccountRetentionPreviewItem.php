<?php

declare(strict_types=1);

namespace App\Identity\Application\Retention;

final readonly class AccountRetentionPreviewItem
{
    public function __construct(
        public string $userId,
        public string $displayName,
        public string $email,
        public string $roleLabel,
        public string $action,
        public ?string $accessEndDateIso = null,
        public ?string $scheduledDeletionAtIso = null,
    ) {
    }
}
