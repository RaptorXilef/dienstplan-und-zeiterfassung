<?php

declare(strict_types=1);

namespace App\WorkspaceStorage\Infrastructure\Persistence\Entity;

use App\Contracts\Security\EncryptedField;
use App\Contracts\Workspace\OvertimeCreditRecord;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'overtime_credits')]
#[ORM\Index(name: 'idx_overtime_credits_facility_date', columns: ['facility_id', 'credit_date'])]
#[ORM\Index(name: 'idx_overtime_credits_facility_staff_date', columns: ['facility_id', 'staff_id', 'credit_date'])]
class OvertimeCreditEntity
{
    #[ORM\Id]
    #[ORM\Column(type: Types::STRING, length: 36)]
    private string $id;

    #[ORM\Column(name: 'facility_id', type: Types::STRING, length: 36)]
    private string $facilityId;

    #[ORM\Column(name: 'staff_id', type: Types::STRING, length: 36)]
    private string $staffId;

    #[ORM\Column(name: 'credit_date', type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $creditDate;

    #[ORM\Column(name: 'minutes', type: Types::INTEGER)]
    private int $minutes;

    #[ORM\Column(name: 'reason_preset', type: Types::STRING, length: 120)]
    private string $reasonPreset;

    #[ORM\Column(name: 'reason', type: Types::TEXT)]
    #[EncryptedField]
    private string $reason;

    #[ORM\Column(name: 'granted_by_user_id', type: Types::STRING, length: 36)]
    private string $grantedByUserId;

    #[ORM\Column(name: 'granted_by_name', type: Types::STRING, length: 180)]
    private string $grantedByName;

    #[ORM\Column(name: 'granted_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $grantedAt;

    #[ORM\Column(name: 'revoked_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $revokedAt = null;

    #[ORM\Column(name: 'revoked_by_user_id', type: Types::STRING, length: 36, nullable: true)]
    private ?string $revokedByUserId = null;

    #[ORM\Column(name: 'revoked_by_name', type: Types::STRING, length: 180, nullable: true)]
    private ?string $revokedByName = null;

    #[ORM\Column(name: 'revocation_reason', type: Types::TEXT, nullable: true)]
    #[EncryptedField]
    private ?string $revocationReason = null;

    public function __construct(OvertimeCreditRecord $record)
    {
        $utc = new \DateTimeZone('UTC');
        $this->id = $record->id;
        $this->facilityId = $record->facilityId;
        $this->staffId = $record->staffId;
        $this->creditDate = new \DateTimeImmutable($record->creditDate.' 00:00:00', $utc);
        $this->minutes = $record->minutes;
        $this->reasonPreset = $record->reasonPreset;
        $this->reason = $record->reason;
        $this->grantedByUserId = $record->grantedByUserId;
        $this->grantedByName = $record->grantedByName;
        $this->grantedAt = $record->grantedAt->setTimezone($utc);
        $this->applyRevocationFromRecord($record);
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getFacilityId(): string
    {
        return $this->facilityId;
    }

    public function getStaffId(): string
    {
        return $this->staffId;
    }

    public function getCreditDate(): \DateTimeImmutable
    {
        return $this->creditDate;
    }

    public function getCreditDateIso(): string
    {
        return $this->creditDate->format('Y-m-d');
    }

    public function applyRevocationFromRecord(OvertimeCreditRecord $record): void
    {
        if ($record->revokedAt === null) {
            return;
        }

        $utc = new \DateTimeZone('UTC');
        $this->revokedAt = $record->revokedAt->setTimezone($utc);
        $this->revokedByUserId = $record->revokedByUserId;
        $this->revokedByName = $record->revokedByName;
        $this->revocationReason = $record->revocationReason;
    }

    public function toRecord(): OvertimeCreditRecord
    {
        return new OvertimeCreditRecord(
            id: $this->id,
            facilityId: $this->facilityId,
            staffId: $this->staffId,
            creditDate: $this->creditDate->format('Y-m-d'),
            minutes: $this->minutes,
            reasonPreset: $this->reasonPreset,
            reason: $this->reason,
            grantedByUserId: $this->grantedByUserId,
            grantedByName: $this->grantedByName,
            grantedAt: $this->grantedAt,
            revokedAt: $this->revokedAt,
            revokedByUserId: $this->revokedByUserId,
            revokedByName: $this->revokedByName,
            revocationReason: $this->revocationReason,
        );
    }
}
