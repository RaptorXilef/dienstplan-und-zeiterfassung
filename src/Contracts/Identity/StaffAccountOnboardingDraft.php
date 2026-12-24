<?php

declare(strict_types=1);

namespace App\Contracts\Identity;

final readonly class StaffAccountOnboardingDraft
{
    public function __construct(
        public string $roleValue,
        public string $displayName,
        public string $email,
        public bool $isFictionalEmail,
        public string $plainPassword,
    ) {
    }
}
