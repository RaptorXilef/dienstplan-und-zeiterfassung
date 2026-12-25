<?php

declare(strict_types=1);

namespace App\Contracts\Identity;

final readonly class LinkedUserTransferSummary
{
    public function __construct(
        public string $userId,
        public string $email,
        public string $displayName,
        public string $roleValue,
        public string $roleLabel,
        public bool $isActive,
        public bool $isFictionalEmail,
    ) {
    }
}
