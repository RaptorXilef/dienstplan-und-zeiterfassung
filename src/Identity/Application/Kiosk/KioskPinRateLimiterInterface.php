<?php

declare(strict_types=1);

namespace App\Identity\Application\Kiosk;

use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\UserId;

interface KioskPinRateLimiterInterface
{
    public function check(FacilityId $facilityId, UserId $userId, string $clientIp): KioskPinRateLimitStatus;

    public function recordFailure(FacilityId $facilityId, UserId $userId, string $clientIp): KioskPinRateLimitStatus;

    public function reset(FacilityId $facilityId, UserId $userId, string $clientIp): void;
}
