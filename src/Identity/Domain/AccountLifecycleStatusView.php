<?php

declare(strict_types=1);

namespace App\Identity\Domain;

final readonly class AccountLifecycleStatusView
{
    public function __construct(
        public AccountLifecycleStatus $status,
        public string $badgeLabel,
        public string $badgeClass,
        public ?string $detailText = null,
    ) {
    }
}
