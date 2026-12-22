<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Infrastructure\Persistence\Entity;

use App\AbsenceRequests\Domain\TimeCorrectionRequestStatus;
use App\Contracts\Security\EncryptedField;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\TimeOfDay;
use App\SharedKernel\Domain\TimeRange;
use App\SharedKernel\Domain\UserId;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'time_correction_requests')]
#[ORM\Index(name: 'idx_time_corr_facility_status', columns: ['facility_id', 'status'])]
#[ORM\Index(name: 'idx_time_corr_facility_staff', columns: ['facility_id', 'staff_id'])]
class TimeCorrectionRequestEntity
{
    public const int MIN_REASON_LENGTH = 5;

    #[ORM\Id]
    #[ORM\Column(type: Types::STRING, length: 36)]
    private string $id;

    #[ORM\Column(name: 'facility_id', type: Types::STRING, length: 36)]
    private string $facilityId;

    #[ORM\Column(name: 'staff_id', type: Types::STRING, length: 36)]
    private string $staffId;

    #[ORM\Column(name: 'requested_by_user_id', type: Types::STRING, length: 36)]
    private string $requestedByUserId;

    #[ORM\Column(name: 'work_date', type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $workDate;

    #[ORM\Column(name: 'proposed_start_hour', type: Types::SMALLINT)]
    private int $proposedStartHour;

    #[ORM\Column(name: 'proposed_start_minute', type: Types::SMALLINT)]
    private int $proposedStartMinute;

    #[ORM\Column(name: 'proposed_end_hour', type: Types::SMALLINT)]
    private int $proposedEndHour;

    #[ORM\Column(name: 'proposed_end_minute', type: Types::SMALLINT)]
    private int $proposedEndMinute;

    #[ORM\Column(name: 'proposed_ends_next_day', type: Types::BOOLEAN, options: ['default' => false])]
    private bool $proposedEndsNextDay = false;

    #[ORM\Column(name: 'proposed_break_minutes', type: Types::INTEGER)]
    private int $proposedBreakMinutes;

    #[ORM\Column(name: 'reason', type: Types::TEXT)]
    #[EncryptedField]
    private string $reason;

    #[ORM\Column(name: 'status', type: Types::STRING, length: 24, enumType: TimeCorrectionRequestStatus::class)]
    private TimeCorrectionRequestStatus $status;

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
        \DateTimeImmutable $workDate,
        int $proposedStartHour,
        int $proposedStartMinute,
        int $proposedEndHour,
        int $proposedEndMinute,
        int $proposedBreakMinutes,
        string $reason,
        ?\DateTimeImmutable $createdAt = null,
        bool $proposedEndsNextDay = false,
    ) {
        $startTime = new TimeOfDay($proposedStartHour, $proposedStartMinute);
        $endTime = new TimeOfDay($proposedEndHour, $proposedEndMinute);

        if ($proposedEndsNextDay) {
            $durationMinutes = (TimeRange::MINUTES_PER_DAY - $startTime->toMinutesSinceMidnight())
                + $endTime->toMinutesSinceMidnight();
            if ($durationMinutes <= 0 || $durationMinutes > TimeRange::MINUTES_PER_DAY) {
                throw new \InvalidArgumentException('Die beantragte Nachtschicht-Dauer muss zwischen 1 Minute und 24 Stunden liegen.');
            }
        } else {
            $range = new TimeRange(start: $startTime, end: $endTime);
            if (!$range->isValid()) {
                throw new \InvalidArgumentException('Die beantragte Endzeit muss nach der Startzeit liegen.');
            }
            $durationMinutes = $range->duration()->toInt();
        }

        if ($proposedBreakMinutes < 0 || $proposedBreakMinutes >= $durationMinutes) {
            throw new \InvalidArgumentException('Die beantragte Pausenzeit muss mindestens 0 Minuten betragen und kuerzer als die Arbeitszeit sein.');
        }

        $trimmedReason = trim($reason);
        if (mb_strlen($trimmedReason) < self::MIN_REASON_LENGTH) {
            throw new \InvalidArgumentException(sprintf('Bitte geben Sie eine Begruendung mit mindestens %d Zeichen an.', self::MIN_REASON_LENGTH));
        }

        $this->id = $id;
        $this->facilityId = $facilityId->toString();
        $this->staffId = $staffId->toString();
        $this->requestedByUserId = $requestedByUserId->toString();
        $this->workDate = $workDate->setTime(0, 0, 0);
        $this->proposedStartHour = $proposedStartHour;
        $this->proposedStartMinute = $proposedStartMinute;
        $this->proposedEndHour = $proposedEndHour;
        $this->proposedEndMinute = $proposedEndMinute;
        $this->proposedEndsNextDay = $proposedEndsNextDay;
        $this->proposedBreakMinutes = $proposedBreakMinutes;
        $this->reason = $trimmedReason;
        $this->status = TimeCorrectionRequestStatus::Pending;
        $this->createdAt = $createdAt ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    public function approve(
        UserId $decidedByUserId,
        string $decidedByDisplayName,
        \DateTimeImmutable $decidedAt,
        ?string $decisionReason = null,
    ): void {
        if ($this->status !== TimeCorrectionRequestStatus::Pending) {
            throw new \InvalidArgumentException('Nur offene Korrekturantraege koennen genehmigt werden.');
        }

        $this->status = TimeCorrectionRequestStatus::Approved;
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
        if ($this->status !== TimeCorrectionRequestStatus::Pending) {
            throw new \InvalidArgumentException('Nur offene Korrekturantraege koennen abgelehnt werden.');
        }

        $this->status = TimeCorrectionRequestStatus::Rejected;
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

    public function getWorkDate(): \DateTimeImmutable
    {
        return $this->workDate;
    }

    public function getWorkDateIso(): string
    {
        return $this->workDate->format('Y-m-d');
    }

    public function getProposedStartHour(): int
    {
        return $this->proposedStartHour;
    }

    public function getProposedStartMinute(): int
    {
        return $this->proposedStartMinute;
    }

    public function getProposedEndHour(): int
    {
        return $this->proposedEndHour;
    }

    public function getProposedEndMinute(): int
    {
        return $this->proposedEndMinute;
    }

    public function isProposedEndsNextDay(): bool
    {
        return $this->proposedEndsNextDay;
    }

    public function getProposedTimeRangeFormatted(): string
    {
        return sprintf(
            '%02d:%02d-%02d:%02d%s',
            $this->proposedStartHour,
            $this->proposedStartMinute,
            $this->proposedEndHour,
            $this->proposedEndMinute,
            $this->proposedEndsNextDay ? ' (+1 Tag)' : '',
        );
    }

    public function getProposedBreakMinutes(): int
    {
        return $this->proposedBreakMinutes;
    }

    public function getReason(): string
    {
        return $this->reason;
    }

    public function getStatus(): TimeCorrectionRequestStatus
    {
        return $this->status;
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
