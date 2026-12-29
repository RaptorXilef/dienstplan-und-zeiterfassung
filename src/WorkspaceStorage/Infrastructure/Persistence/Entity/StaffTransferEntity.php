<?php

declare(strict_types=1);

namespace App\WorkspaceStorage\Infrastructure\Persistence\Entity;

use App\Contracts\Workspace\StaffTransferRecord;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'staff_transfers')]
#[ORM\UniqueConstraint(name: 'uniq_staff_transfers_source_staff', columns: ['source_staff_id'])]
#[ORM\Index(name: 'idx_staff_transfers_source', columns: ['source_facility_id', 'source_staff_id'])]
#[ORM\Index(name: 'idx_staff_transfers_target', columns: ['target_facility_id', 'target_staff_id'])]
#[ORM\Index(name: 'idx_staff_transfers_target_staff', columns: ['target_staff_id'])]
#[ORM\Index(name: 'idx_staff_transfers_pending_relink', columns: ['user_relinked_at', 'effective_date'])]
class StaffTransferEntity
{
    #[ORM\Id]
    #[ORM\Column(type: Types::STRING, length: 36)]
    private string $id;

    #[ORM\Column(name: 'carrier_id', type: Types::STRING, length: 36)]
    private string $carrierId;

    #[ORM\Column(name: 'source_facility_id', type: Types::STRING, length: 36)]
    private string $sourceFacilityId;

    #[ORM\Column(name: 'source_staff_id', type: Types::STRING, length: 36)]
    private string $sourceStaffId;

    #[ORM\Column(name: 'target_facility_id', type: Types::STRING, length: 36)]
    private string $targetFacilityId;

    #[ORM\Column(name: 'target_staff_id', type: Types::STRING, length: 36)]
    private string $targetStaffId;

    #[ORM\Column(name: 'effective_date', type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $effectiveDate;

    #[ORM\Column(name: 'linked_user_id', type: Types::STRING, length: 36, nullable: true)]
    private ?string $linkedUserId = null;

    #[ORM\Column(name: 'user_relinked_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $userRelinkedAt = null;

    #[ORM\Column(name: 'note', type: Types::STRING, length: 255, nullable: true)]
    private ?string $note = null;

    #[ORM\Column(name: 'created_by_user_id', type: Types::STRING, length: 36)]
    private string $createdByUserId;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    public function __construct(StaffTransferRecord $record)
    {
        $utc = new \DateTimeZone('UTC');
        $this->id = $record->id;
        $this->carrierId = $record->carrierId;
        $this->sourceFacilityId = $record->sourceFacilityId;
        $this->sourceStaffId = $record->sourceStaffId;
        $this->targetFacilityId = $record->targetFacilityId;
        $this->targetStaffId = $record->targetStaffId;
        $this->effectiveDate = new \DateTimeImmutable($record->effectiveDate.' 00:00:00', $utc);
        $this->linkedUserId = $record->linkedUserId;
        $this->userRelinkedAt = $record->userRelinkedAt?->setTimezone($utc);
        $this->note = $record->note;
        $this->createdByUserId = $record->createdByUserId;
        $this->createdAt = $record->createdAt->setTimezone($utc);
    }

    public function markUserRelinked(\DateTimeImmutable $relinkedAt): void
    {
        $this->userRelinkedAt = $relinkedAt->setTimezone(new \DateTimeZone('UTC'));
    }

    public function toRecord(): StaffTransferRecord
    {
        return new StaffTransferRecord(
            id: $this->id,
            carrierId: $this->carrierId,
            sourceFacilityId: $this->sourceFacilityId,
            sourceStaffId: $this->sourceStaffId,
            targetFacilityId: $this->targetFacilityId,
            targetStaffId: $this->targetStaffId,
            effectiveDate: $this->effectiveDate->format('Y-m-d'),
            createdByUserId: $this->createdByUserId,
            createdAt: $this->createdAt,
            linkedUserId: $this->linkedUserId,
            userRelinkedAt: $this->userRelinkedAt,
            note: $this->note,
        );
    }
}
