<?php

declare(strict_types=1);

namespace App\Identity\Domain\Kiosk;

final readonly class KioskCardItem
{
    public function __construct(
        public string $userId,
        public string $displayName,
        public string $initials,
        public bool $hasAvatar,
        public ?\DateTimeImmutable $lastUsedAt,
    ) {
    }
}
