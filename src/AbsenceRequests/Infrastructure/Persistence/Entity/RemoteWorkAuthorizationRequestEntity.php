<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Infrastructure\Persistence\Entity;

use App\AbsenceRequests\Domain\RemoteWorkRequestStatus;
use App\Contracts\Security\EncryptedField;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\UserId;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'remote_work_requests')]
#[ORM\Index(name: 'idx_remote_work_req_facility_status', columns: ['facility_id', 'status'])]
#[ORM\Index(name: 'idx_remote_work_req_facility_staff', columns: ['facility_id', 'staff_id'])]
class RemoteWorkAuthorizationRequestEntity
{
    public const int MAX_REASON_LENGTH = 500;

    #[ORM\Id]
    #[ORM\Column(type: Types::STRING, length: 36)]
    private string $id;

    #[ORM\Column(name: 'facility_id', type: Types::STRING, length: 36)]
    private string $facilityId;

    #[ORM\Column(name: 'staff_id', type: Types::STRING, length: 36)]
    private string $staffId;

    #[ORM\Column(name: 'requested_by_user_id', type: Types::STRING, length: 36)]
    private string $requestedByUserId;

    #[ORM\Column(name: 'status', type: Types::STRING, length: 24, enumType: RemoteWorkRequestStatus::class)]
    private RemoteWorkRequestStatus $status;

    #[ORM\Column(name: 'reason', type: Types::TEXT, nullable: true)]
    #[EncryptedField]
    private ?string $reason = null;

    #[ORM\Column(name: 'decided_by_user_id', type: Types::STRING, length: 36, nullable: true)]
    private ?string $decidedByUserId = null;

    #[ORM\Column(name: 'decided_by_display_name', type: Types::STRING, length: 160, nullable: true)]
    private ?string $decidedByDisplayName = null;

    #[ORM\Column(name: 'decision_reason', type: Types::TEXT, nullable: true)]
    #[EncryptedField]
    private ?string $decisionReason = null;

    #[ORM\Column(name: 'decided_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $decidedAt = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    public function __construct(
        string $id,
        FacilityId $facilityId,
        StaffId $staffId,
        UserId $requestedByUserId,
        ?string $reason = null,
        ?\DateTimeImmutable $createdAt = null,
    ) {
        $trimmedReason = $reason !== null ? trim($reason) : '';
        if (mb_strlen($trimmedReason) > self::MAX_REASON_LENGTH) {
            throw new \InvalidArgumentException(sprintf('Die Begruendung darf hoechstens %d Zeichen lang sein.', self::MAX_REASON_LENGTH));
        }

        $this->id = $id;
        $this->facilityId = $facilityId->toString();
        $this->staffId = $staffId->toString();
        $this->requestedByUserId = $requestedByUserId->toString();
        $this->status = RemoteWorkRequestStatus::Pending;
        $this->reason = $trimmedReason !== '' ? $trimmedReason : null;
        $this->createdAt = $createdAt ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    public function approve(
        UserId $decidedByUserId,
        string $decidedByDisplayName,
        \DateTimeImmutable $decidedAt,
        ?string $decisionReason = null,
    ): void {
        if ($this->status !== RemoteWorkRequestStatus::Pending) {
            throw new \InvalidArgumentException('Nur offene Homeoffice-Antraege koennen freigeschaltet werden.');
        }

        $this->status = RemoteWorkRequestStatus::Approved;
        $this->decidedByUserId = $decidedByUserId->toString();
        $this->decidedByDisplayName = trim($decidedByDisplayName);
        $trimmedReason = $decisionReason !== null ? trim($decisionReason) : '';
        $this->decisionReason = $trimmedReason !== '' ? $trimmedReason : null;
        $this->decidedAt = $decidedAt;
    }

    public function reject(
        UserId $decidedByUserId,
        string $decidedByDisplayName,
        \DateTimeImmutable $decidedAt,
        ?string $decisionReason = null,
    ): void {
        if ($this->status !== RemoteWorkRequestStatus::Pending) {
            throw new \InvalidArgumentException('Nur offene Homeoffice-Antraege koennen abgelehnt werden.');
        }

        $this->status = RemoteWorkRequestStatus::Rejected;
        $this->decidedByUserId = $decidedByUserId->toString();
        $this->decidedByDisplayName = trim($decidedByDisplayName);
        $trimmedReason = $decisionReason !== null ? trim($decisionReason) : '';
        $this->decisionReason = $trimmedReason !== '' ? $trimmedReason : null;
        $this->decidedAt = $decidedAt;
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

    public function getRequestedByUserId(): UserId
    {
        return UserId::fromString($this->requestedByUserId);
    }

    public function getStatus(): RemoteWorkRequestStatus
    {
        return $this->status;
    }

    public function getReason(): ?string
    {
        return $this->reason;
    }

    public function getDecidedByUserId(): ?UserId
    {
        return $this->decidedByUserId !== null ? UserId::fromString($this->decidedByUserId) : null;
    }

    public function getDecidedByDisplayName(): ?string
    {
        return $this->decidedByDisplayName;
    }

    public function getDecisionReason(): ?string
    {
        return $this->decisionReason;
    }

    public function getDecidedAt(): ?\DateTimeImmutable
    {
        return $this->decidedAt;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
