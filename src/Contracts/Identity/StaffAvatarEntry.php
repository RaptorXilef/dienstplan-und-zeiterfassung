<?php

declare(strict_types=1);

namespace App\Contracts\Identity;

final readonly class StaffAvatarEntry
{
    public function __construct(
        public string $userId,
        public string $avatarUrl,
        public ?string $dataUri = null,
    ) {
    }
}
