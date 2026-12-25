<?php

declare(strict_types=1);

namespace App\Contracts\Notifications;

use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;

final readonly class MailRecipientProfile
{
    public function __construct(
        public string $email,
        public string $displayName,
        public ?FacilityId $facilityId,
        public ?CarrierId $carrierId,
        public bool $isActive,
        public UserMailPreferences $preferences,
        public bool $isFictionalEmail = false,
    ) {
    }
}
