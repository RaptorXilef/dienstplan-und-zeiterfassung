<?php

declare(strict_types=1);

namespace App\WorkspaceStorage\Infrastructure\Persistence\Entity;

use App\Contracts\Workspace\StaffSecondmentRecord;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'staff_secondments')]
#[ORM\Index(name: 'idx_staff_secondments_source_range', columns: ['source_facility_id', 'start_date', 'end_date'])]
#[ORM\Index(name: 'idx_staff_secondments_target_range', columns: ['target_facility_id', 'start_date', 'end_date'])]
#[ORM\Index(name: 'idx_staff_secondments_staff_range', columns: ['staff_id', 'start_date', 'end_date'])]
class StaffSecondmentEntity
{
    #[ORM\Id]
    #[ORM\Column(type: Types::STRING, length: 36)]
    private string $id;

    #[ORM\Column(name: 'carrier_id', type: Types::STRING, length: 36)]
    private string $carrierId;

    #[ORM\Column(name: 'staff_id', type: Types::STRING, length: 36)]
    private string $staffId;

    #[ORM\Column(name: 'source_facility_id', type: Types::STRING, length: 36)]
    private string $sourceFacilityId;

    #[ORM\Column(name: 'target_facility_id', type: Types::STRING, length: 36)]
    private string $targetFacilityId;

    #[ORM\Column(name: 'target_area_id', type: Types::STRING, length: 36, nullable: true)]
    private ?string $targetAreaId = null;

    #[ORM\Column(name: 'start_date', type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $startDate;

    #[ORM\Column(name: 'end_date', type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $endDate;

    #[ORM\Column(name: 'note', type: Types::STRING, length: 255, nullable: true)]
    private ?string $note = null;

    #[ORM\Column(name: 'created_by_user_id', type: Types::STRING, length: 36)]
    private string $createdByUserId;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'cancelled_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $cancelledAt = null;

    #[ORM\Column(name: 'cancelled_by_user_id', type: Types::STRING, length: 36, nullable: true)]
    private ?string $cancelledByUserId = null;

    public function __construct(StaffSecondmentRecord $record)
    {
        $utc = new \DateTimeZone('UTC');
        $this->id = $record->id;
        $this->carrierId = $record->carrierId;
        $this->staffId = $record->staffId;
        $this->sourceFacilityId = $record->sourceFacilityId;
        $this->targetFacilityId = $record->targetFacilityId;
        $this->targetAreaId = $record->targetAreaId;
        $this->startDate = new \DateTimeImmutable($record->startDate.' 00:00:00', $utc);
        $this->endDate = new \DateTimeImmutable($record->endDate.' 00:00:00', $utc);
        $this->note = $record->note;
        $this->createdByUserId = $record->createdByUserId;
        $this->createdAt = $record->createdAt->setTimezone($utc);
        $this->cancelledAt = $record->cancelledAt?->setTimezone($utc);
        $this->cancelledByUserId = $record->cancelledByUserId;
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function applyFromRecord(StaffSecondmentRecord $record): void
    {
        $utc = new \DateTimeZone('UTC');
        $this->targetAreaId = $record->targetAreaId;
        $this->startDate = new \DateTimeImmutable($record->startDate.' 00:00:00', $utc);
        $this->endDate = new \DateTimeImmutable($record->endDate.' 00:00:00', $utc);
        $this->note = $record->note;
        $this->cancelledAt = $record->cancelledAt?->setTimezone($utc);
        $this->cancelledByUserId = $record->cancelledByUserId;
    }

    public function cancel(string $cancelledByUserId, \DateTimeImmutable $cancelledAt): void
    {
        $this->cancelledAt = $cancelledAt->setTimezone(new \DateTimeZone('UTC'));
        $this->cancelledByUserId = $cancelledByUserId;
    }

    public function shortenEndDate(string $newEndDateIso): void
    {
        $this->endDate = new \DateTimeImmutable($newEndDateIso.' 00:00:00', new \DateTimeZone('UTC'));
    }

    public function toRecord(): StaffSecondmentRecord
    {
        return new StaffSecondmentRecord(
            id: $this->id,
            carrierId: $this->carrierId,
            staffId: $this->staffId,
            sourceFacilityId: $this->sourceFacilityId,
            targetFacilityId: $this->targetFacilityId,
            startDate: $this->startDate->format('Y-m-d'),
            endDate: $this->endDate->format('Y-m-d'),
            createdByUserId: $this->createdByUserId,
            createdAt: $this->createdAt,
            targetAreaId: $this->targetAreaId,
            note: $this->note,
            cancelledAt: $this->cancelledAt,
            cancelledByUserId: $this->cancelledByUserId,
        );
    }
}
