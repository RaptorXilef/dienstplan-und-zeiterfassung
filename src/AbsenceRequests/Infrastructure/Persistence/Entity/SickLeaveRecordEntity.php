<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Infrastructure\Persistence\Entity;

use App\AbsenceRequests\Domain\SickLeaveType;
use App\Contracts\Security\EncryptedField;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\UserId;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'sick_leave_records')]
#[ORM\Index(name: 'idx_sick_leave_facility_dates', columns: ['facility_id', 'start_date', 'end_date'])]
#[ORM\Index(name: 'idx_sick_leave_facility_staff', columns: ['facility_id', 'staff_id'])]
class SickLeaveRecordEntity
{
    #[ORM\Id]
    #[ORM\Column(type: Types::STRING, length: 36)]
    private string $id;

    #[ORM\Column(name: 'facility_id', type: Types::STRING, length: 36)]
    private string $facilityId;

    #[ORM\Column(name: 'staff_id', type: Types::STRING, length: 36)]
    private string $staffId;

    #[ORM\Column(name: 'sick_leave_type', type: Types::STRING, length: 32, enumType: SickLeaveType::class)]
    private SickLeaveType $sickLeaveType;

    #[ORM\Column(name: 'start_date', type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $startDate;

    #[ORM\Column(name: 'end_date', type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $endDate;

    #[ORM\Column(name: 'recorded_by_user_id', type: Types::STRING, length: 36)]
    private string $recordedByUserId;

    #[ORM\Column(name: 'note', type: Types::TEXT, nullable: true)]
    #[EncryptedField]
    private ?string $note;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    public function __construct(
        string $id,
        FacilityId $facilityId,
        StaffId $staffId,
        SickLeaveType $sickLeaveType,
        \DateTimeImmutable $startDate,
        \DateTimeImmutable $endDate,
        UserId $recordedByUserId,
        ?string $note = null,
        ?\DateTimeImmutable $createdAt = null,
    ) {
        $normalizedStart = $startDate->setTime(0, 0, 0);
        $normalizedEnd = $endDate->setTime(0, 0, 0);
        if ($normalizedEnd < $normalizedStart) {
            throw new \InvalidArgumentException('Das Enddatum der Krankmeldung darf nicht vor dem Startdatum liegen.');
        }

        $this->id = $id;
        $this->facilityId = $facilityId->toString();
        $this->staffId = $staffId->toString();
        $this->sickLeaveType = $sickLeaveType;
        $this->startDate = $normalizedStart;
        $this->endDate = $normalizedEnd;
        $this->recordedByUserId = $recordedByUserId->toString();
        $trimmedNote = $note !== null ? trim($note) : '';
        $this->note = $trimmedNote !== '' ? $trimmedNote : null;
        $this->createdAt = $createdAt ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getFacilityId(): FacilityId
    {
        return FacilityId::fromString($this->facilityId);
    }

    public function getFacilityIdString(): string
    {
        return $this->facilityId;
    }

    public function getStaffId(): StaffId
    {
        return StaffId::fromString($this->staffId);
    }

    public function getStaffIdString(): string
    {
        return $this->staffId;
    }

    public function getSickLeaveType(): SickLeaveType
    {
        return $this->sickLeaveType;
    }

    public function getStartDate(): \DateTimeImmutable
    {
        return $this->startDate;
    }

    public function getEndDate(): \DateTimeImmutable
    {
        return $this->endDate;
    }

    public function getStartDateIso(): string
    {
        return $this->startDate->format('Y-m-d');
    }

    public function getEndDateIso(): string
    {
        return $this->endDate->format('Y-m-d');
    }

    public function getRecordedByUserId(): UserId
    {
        return UserId::fromString($this->recordedByUserId);
    }

    public function getNote(): ?string
    {
        return $this->note;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
