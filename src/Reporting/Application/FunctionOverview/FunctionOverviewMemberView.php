<?php

declare(strict_types=1);

namespace App\Reporting\Application\FunctionOverview;

final readonly class FunctionOverviewMemberView
{
    public function __construct(
        public string $staffId,
        public string $displayName,
        public string $initials,
        public string $facilityId,
        public string $facilityName,
        public ?string $validUntilIso = null,
        public ?string $validUntilGerman = null,
        public bool $isExpired = false,
        public bool $isExpiringSoon = false,
        public ?string $avatarUrl = null,
        public ?string $avatarDataUri = null,
    ) {
    }
}
