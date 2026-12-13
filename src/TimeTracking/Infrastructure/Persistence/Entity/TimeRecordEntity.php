<?php

declare(strict_types=1);

namespace App\TimeTracking\Infrastructure\Persistence\Entity;

use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\TimeTracking\Domain\PunchSessionStatus;
use App\TimeTracking\Domain\PunchState;
use App\TimeTracking\Domain\TimeEntryConfirmationStatus;
use App\TimeTracking\Domain\TimeInterval;
use App\TimeTracking\Domain\TrackedWorkTimeResult;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * @phpstan-import-type SerializedTimeInterval from TimeInterval
 */
#[ORM\Entity]
#[ORM\Table(name: 'time_records')]
#[ORM\UniqueConstraint(name: 'uniq_time_record_facility_staff_date', columns: ['facility_id', 'staff_id', 'work_date'])]
#[ORM\Index(name: 'idx_time_record_facility_date', columns: ['facility_id', 'work_date'])]
#[ORM\Index(name: 'idx_time_record_facility_staff', columns: ['facility_id', 'staff_id'])]
class TimeRecordEntity
{
    #[ORM\Id]
    #[ORM\Column(type: Types::STRING, length: 36)]
    private string $id;

    #[ORM\Column(name: 'facility_id', type: Types::STRING, length: 36)]
    private string $facilityId;

    #[ORM\Column(name: 'staff_id', type: Types::STRING, length: 36)]
    private string $staffId;

    #[ORM\Column(name: 'work_date', type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $workDate;

    #[ORM\Column(name: 'status', type: Types::STRING, length: 32, enumType: PunchSessionStatus::class)]
    private PunchSessionStatus $status;

    /**
     * @var list<SerializedTimeInterval>
     */
    #[ORM\Column(name: 'segments_json', type: Types::JSON)]
    private array $segmentsJson = [];

    /**
     * @var list<SerializedTimeInterval>
     */
    #[ORM\Column(name: 'breaks_json', type: Types::JSON)]
    private array $breaksJson = [];

    #[ORM\Column(name: 'stamped_break_minutes', type: Types::INTEGER)]
    private int $stampedBreakMinutes = 0;

    #[ORM\Column(name: 'effective_break_minutes', type: Types::INTEGER)]
    private int $effectiveBreakMinutes = 0;

    #[ORM\Column(name: 'gross_minutes', type: Types::INTEGER)]
    private int $grossMinutes = 0;

    #[ORM\Column(name: 'net_minutes', type: Types::INTEGER)]
    private int $netMinutes = 0;

    #[ORM\Column(name: 'was_retroactively_edited', type: Types::BOOLEAN, options: ['default' => false])]
    private bool $wasRetroactivelyEdited = false;

    #[ORM\Column(name: 'confirmation_status', type: Types::STRING, length: 40, enumType: TimeEntryConfirmationStatus::class)]
    private TimeEntryConfirmationStatus $confirmationStatus = TimeEntryConfirmationStatus::NotModified;

    #[ORM\Column(name: 'employee_dispute_note', type: Types::TEXT, nullable: true)]
    private ?string $employeeDisputeNote = null;

    #[ORM\Column(name: 'confirmed_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $confirmedAt = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    public function __construct(
        string $id,
        FacilityId $facilityId,
        StaffId $staffId,
        \DateTimeImmutable $workDate,
        ?\DateTimeImmutable $now = null,
    ) {
        $this->id = $id;
        $this->facilityId = $facilityId->toString();
        $this->staffId = $staffId->toString();
        $this->workDate = $workDate->setTime(0, 0, 0);
        $this->status = PunchSessionStatus::NotStarted;
        $timestamp = $now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $this->createdAt = $timestamp;
        $this->updatedAt = $timestamp;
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

    public function getWorkDate(): \DateTimeImmutable
    {
        return $this->workDate;
    }

    public function getWorkDateIso(): string
    {
        return $this->workDate->format('Y-m-d');
    }

    public function getStatus(): PunchSessionStatus
    {
        return $this->status;
    }

    /**
     * @return list<TimeInterval>
     */
    public function getSegments(): array
    {
        return array_map(
            static fn (array $item): TimeInterval => TimeInterval::fromArray($item),
            $this->segmentsJson,
        );
    }

    /**
     * @return list<TimeInterval>
     */
    public function getBreaks(): array
    {
        return array_map(
            static fn (array $item): TimeInterval => TimeInterval::fromArray($item),
            $this->breaksJson,
        );
    }

    public function toPunchState(): PunchState
    {
        return new PunchState(
            status: $this->status,
            segments: $this->getSegments(),
            breaks: $this->getBreaks(),
        );
    }

    public function getStampedBreakMinutes(): int
    {
        return $this->stampedBreakMinutes;
    }

    public function getEffectiveBreakMinutes(): int
    {
        return $this->effectiveBreakMinutes;
    }

    public function getGrossMinutes(): int
    {
        return $this->grossMinutes;
    }

    public function getNetMinutes(): int
    {
        return $this->netMinutes;
    }

    public function wasRetroactivelyEdited(): bool
    {
        return $this->wasRetroactivelyEdited;
    }

    public function getConfirmationStatus(): TimeEntryConfirmationStatus
    {
        return $this->confirmationStatus;
    }

    public function getEmployeeDisputeNote(): ?string
    {
        return $this->employeeDisputeNote;
    }

    public function getConfirmedAt(): ?\DateTimeImmutable
    {
        return $this->confirmedAt;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    /**
     * @return array{
     *     status: string,
     *     segments: list<SerializedTimeInterval>,
     *     breaks: list<SerializedTimeInterval>,
     *     stampedBreakMinutes: int,
     *     effectiveBreakMinutes: int,
     *     grossMinutes: int,
     *     netMinutes: int
     * }
     */
    public function toRevisionSnapshot(): array
    {
        return [
            'status' => $this->status->value,
            'segments' => $this->segmentsJson,
            'breaks' => $this->breaksJson,
            'stampedBreakMinutes' => $this->stampedBreakMinutes,
            'effectiveBreakMinutes' => $this->effectiveBreakMinutes,
            'grossMinutes' => $this->grossMinutes,
            'netMinutes' => $this->netMinutes,
        ];
    }

    public function applyPunchTransition(
        PunchState $newState,
        TrackedWorkTimeResult $calculation,
        \DateTimeImmutable $now,
    ): void {
        $this->status = $newState->status;
        $this->segmentsJson = array_map(
            static fn (TimeInterval $interval): array => $interval->toArray(),
            $newState->segments,
        );
        $this->breaksJson = array_map(
            static fn (TimeInterval $interval): array => $interval->toArray(),
            $newState->breaks,
        );
        $this->stampedBreakMinutes = $calculation->stampedBreakMinutes->toInt();
        $this->effectiveBreakMinutes = $calculation->effectiveBreakMinutes->toInt();
        $this->grossMinutes = $calculation->grossMinutes->toInt();
        $this->netMinutes = $calculation->netMinutes->toInt();
        $this->updatedAt = $now;
    }

    /**
     * @param list<TimeInterval> $newSegments
     * @param list<TimeInterval> $newBreaks
     */
    public function applyRetroactiveEdit(
        array $newSegments,
        array $newBreaks,
        TrackedWorkTimeResult $calculation,
        \DateTimeImmutable $now,
    ): void {
        $this->status = PunchSessionStatus::CheckedOut;
        $this->segmentsJson = array_map(
            static fn (TimeInterval $interval): array => $interval->toArray(),
            $newSegments,
        );
        $this->breaksJson = array_map(
            static fn (TimeInterval $interval): array => $interval->toArray(),
            $newBreaks,
        );
        $this->stampedBreakMinutes = $calculation->stampedBreakMinutes->toInt();
        $this->effectiveBreakMinutes = $calculation->effectiveBreakMinutes->toInt();
        $this->grossMinutes = $calculation->grossMinutes->toInt();
        $this->netMinutes = $calculation->netMinutes->toInt();
        $this->wasRetroactivelyEdited = true;
        $this->confirmationStatus = TimeEntryConfirmationStatus::PendingEmployeeConfirmation;
        $this->confirmedAt = null;
        $this->employeeDisputeNote = null;
        $this->updatedAt = $now;
    }

    public function confirmByEmployee(\DateTimeImmutable $now): void
    {
        $this->confirmationStatus = TimeEntryConfirmationStatus::ConfirmedByEmployee;
        $this->confirmedAt = $now;
        $this->employeeDisputeNote = null;
        $this->updatedAt = $now;
    }

    public function disputeByEmployee(string $note, \DateTimeImmutable $now): void
    {
        $this->confirmationStatus = TimeEntryConfirmationStatus::DisputedByEmployee;
        $this->confirmedAt = null;
        $this->employeeDisputeNote = trim($note);
        $this->updatedAt = $now;
    }
}
