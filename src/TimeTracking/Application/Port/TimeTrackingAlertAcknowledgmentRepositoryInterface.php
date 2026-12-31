<?php

declare(strict_types=1);

namespace App\TimeTracking\Application\Port;

use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\UserId;
use App\TimeTracking\Infrastructure\Persistence\Entity\TimeTrackingAlertAcknowledgmentEntity;

interface TimeTrackingAlertAcknowledgmentRepositoryInterface
{
    /**
     * @return array<string, TimeTrackingAlertAcknowledgmentEntity> keyed by alertKey
     */
    public function findAcknowledgedByFacility(FacilityId $facilityId): array;

    public function acknowledge(
        FacilityId $facilityId,
        string $alertKey,
        UserId $actorUserId,
        \DateTimeImmutable $nowUtc,
    ): void;

    public function reopen(FacilityId $facilityId, string $alertKey): void;
}
