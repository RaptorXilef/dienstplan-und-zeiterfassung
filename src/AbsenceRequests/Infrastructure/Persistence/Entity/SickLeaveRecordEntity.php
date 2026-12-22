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
    public const string SOURCE_MANAGEMENT = 'management';
    public const string SOURCE_SELF_SERVICE = 'self_service';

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

    #[ORM\Column(name: 'source', type: Types::STRING, length: 24, options: ['default' => self::SOURCE_MANAGEMENT])]
    private string $source = self::SOURCE_MANAGEMENT;

    #[ORM\Column(name: 'certificate_requested_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $certificateRequestedAt = null;

    #[ORM\Column(name: 'certificate_requested_by_user_id', type: Types::STRING, length: 36, nullable: true)]
    private ?string $certificateRequestedByUserId = null;

    #[ORM\Column(name: 'certificate_requested_by_display_name', type: Types::STRING, length: 160, nullable: true)]
    private ?string $certificateRequestedByDisplayName = null;

    #[ORM\Column(name: 'certificate_request_note', type: Types::TEXT, nullable: true)]
    #[EncryptedField]
    private ?string $certificateRequestNote = null;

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
        string $source = self::SOURCE_MANAGEMENT,
    ) {
        $normalizedStart = $startDate->setTime(0, 0, 0);
        $normalizedEnd = $endDate->setTime(0, 0, 0);
        if ($normalizedEnd < $normalizedStart) {
            throw new \InvalidArgumentException('Das Enddatum der Krankmeldung darf nicht vor dem Startdatum liegen.');
        }

        if (!in_array($source, [self::SOURCE_MANAGEMENT, self::SOURCE_SELF_SERVICE], true)) {
            throw new \InvalidArgumentException('Ungueltige Quelle fuer Krankmeldung.');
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
        $this->source = $source;
        $this->createdAt = $createdAt ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    public function requireCertificate(
        UserId $requestedByUserId,
        string $requestedByDisplayName,
        \DateTimeImmutable $requestedAt,
        ?string $note = null,
    ): void {
        if ($this->sickLeaveType !== SickLeaveType::Karenztag) {
            throw new \InvalidArgumentException('Ein Attest kann nur fuer Krankmeldungen ohne Attest (Karenztag / KO) nachtraeglich angefordert werden.');
        }

        $this->sickLeaveType = SickLeaveType::KrankMitAttest;
        $this->certificateRequestedAt = $requestedAt;
        $this->certificateRequestedByUserId = $requestedByUserId->toString();
        $this->certificateRequestedByDisplayName = trim($requestedByDisplayName);
        $trimmedNote = $note !== null ? trim($note) : '';
        $this->certificateRequestNote = $trimmedNote !== '' ? $trimmedNote : null;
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

    public function getSource(): string
    {
        return $this->source;
    }

    public function isSelfService(): bool
    {
        return $this->source === self::SOURCE_SELF_SERVICE;
    }

    public function isCertificateRequested(): bool
    {
        return $this->certificateRequestedAt !== null;
    }

    public function getCertificateRequestedAt(): ?\DateTimeImmutable
    {
        return $this->certificateRequestedAt;
    }

    public function getCertificateRequestedByUserId(): ?UserId
    {
        return $this->certificateRequestedByUserId !== null ? UserId::fromString($this->certificateRequestedByUserId) : null;
    }

    public function getCertificateRequestedByDisplayName(): ?string
    {
        return $this->certificateRequestedByDisplayName;
    }

    public function getCertificateRequestNote(): ?string
    {
        return $this->certificateRequestNote;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
