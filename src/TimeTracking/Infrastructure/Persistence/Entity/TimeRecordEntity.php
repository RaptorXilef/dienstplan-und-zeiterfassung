<?php

declare(strict_types=1);

namespace App\TimeTracking\Infrastructure\Persistence\Entity;

use App\Contracts\Security\EncryptedField;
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

    /**
     * Immutable physical presence segments (never overwritten by billing time choices or retroactive edits).
     *
     * @var list<SerializedTimeInterval>|null
     */
    #[ORM\Column(name: 'physical_segments_json', type: Types::JSON, nullable: true)]
    private ?array $physicalSegmentsJson = null;

    /**
     * Immutable physical break punches.
     *
     * @var list<SerializedTimeInterval>|null
     */
    #[ORM\Column(name: 'physical_breaks_json', type: Types::JSON, nullable: true)]
    private ?array $physicalBreaksJson = null;

    #[ORM\Column(name: 'stamped_break_minutes', type: Types::INTEGER)]
    private int $stampedBreakMinutes = 0;

    #[ORM\Column(name: 'raw_stamped_break_minutes', type: Types::INTEGER, options: ['default' => 0])]
    private int $rawStampedBreakMinutes = 0;

    #[ORM\Column(name: 'applied_break_grace_minutes', type: Types::INTEGER, options: ['default' => 0])]
    private int $appliedBreakGraceMinutes = 0;

    #[ORM\Column(name: 'effective_break_minutes', type: Types::INTEGER)]
    private int $effectiveBreakMinutes = 0;

    #[ORM\Column(name: 'gross_minutes', type: Types::INTEGER)]
    private int $grossMinutes = 0;

    #[ORM\Column(name: 'net_minutes', type: Types::INTEGER)]
    private int $netMinutes = 0;

    #[ORM\Column(name: 'planned_shift_summary', type: Types::STRING, length: 64, nullable: true)]
    private ?string $plannedShiftSummary = null;

    #[ORM\Column(name: 'billing_start_choice', type: Types::STRING, length: 16, nullable: true)]
    private ?string $billingStartChoice = null;

    #[ORM\Column(name: 'billing_end_choice', type: Types::STRING, length: 16, nullable: true)]
    private ?string $billingEndChoice = null;

    #[ORM\Column(name: 'spontaneous_overtime_without_break', type: Types::BOOLEAN, options: ['default' => false])]
    private bool $spontaneousOvertimeWithoutBreak = false;

    #[ORM\Column(name: 'spontaneous_overtime_reason', type: Types::TEXT, nullable: true)]
    #[EncryptedField]
    private ?string $spontaneousOvertimeReason = null;

    #[ORM\Column(name: 'spontaneous_overtime_minutes', type: Types::INTEGER, options: ['default' => 0])]
    private int $spontaneousOvertimeMinutes = 0;

    #[ORM\Column(name: 'early_start_reason', type: Types::TEXT, nullable: true)]
    #[EncryptedField]
    private ?string $earlyStartReason = null;

    #[ORM\Column(name: 'early_start_minutes', type: Types::INTEGER, options: ['default' => 0])]
    private int $earlyStartMinutes = 0;

    #[ORM\Column(name: 'statutory_break_warning_triggered', type: Types::BOOLEAN, options: ['default' => false])]
    private bool $statutoryBreakWarningTriggered = false;

    #[ORM\Column(name: 'was_retroactively_edited', type: Types::BOOLEAN, options: ['default' => false])]
    private bool $wasRetroactivelyEdited = false;

    #[ORM\Column(name: 'confirmation_status', type: Types::STRING, length: 40, enumType: TimeEntryConfirmationStatus::class)]
    private TimeEntryConfirmationStatus $confirmationStatus = TimeEntryConfirmationStatus::NotModified;

    #[ORM\Column(name: 'employee_dispute_note', type: Types::TEXT, nullable: true)]
    #[EncryptedField]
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
        $timestamp = $now ?? new \DateTimeImmutable('now');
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
            TimeInterval::fromArray(...),
            $this->segmentsJson,
        );
    }

    /**
     * @return list<TimeInterval>
     */
    public function getBreaks(): array
    {
        return array_map(
            TimeInterval::fromArray(...),
            $this->breaksJson,
        );
    }

    /**
     * @return list<TimeInterval>
     */
    public function getPhysicalSegments(): array
    {
        $source = $this->physicalSegmentsJson ?? $this->segmentsJson;

        return array_map(
            TimeInterval::fromArray(...),
            $source,
        );
    }

    /**
     * @return list<TimeInterval>
     */
    public function getPhysicalBreaks(): array
    {
        $source = $this->physicalBreaksJson ?? $this->breaksJson;

        return array_map(
            TimeInterval::fromArray(...),
            $source,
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

    public function toPhysicalPunchState(): PunchState
    {
        return new PunchState(
            status: $this->status,
            segments: $this->getPhysicalSegments(),
            breaks: $this->getPhysicalBreaks(),
        );
    }

    public function getStampedBreakMinutes(): int
    {
        return $this->stampedBreakMinutes;
    }

    public function getRawStampedBreakMinutes(): int
    {
        return $this->rawStampedBreakMinutes;
    }

    public function getAppliedBreakGraceMinutes(): int
    {
        return $this->appliedBreakGraceMinutes;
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

    public function getPlannedShiftSummary(): ?string
    {
        return $this->plannedShiftSummary;
    }

    public function getBillingStartChoice(): ?string
    {
        return $this->billingStartChoice;
    }

    public function getBillingEndChoice(): ?string
    {
        return $this->billingEndChoice;
    }

    public function isSpontaneousOvertimeWithoutBreak(): bool
    {
        return $this->spontaneousOvertimeWithoutBreak;
    }

    public function getSpontaneousOvertimeReason(): ?string
    {
        return $this->spontaneousOvertimeReason;
    }

    public function getSpontaneousOvertimeMinutes(): int
    {
        return $this->spontaneousOvertimeMinutes;
    }

    public function getEarlyStartReason(): ?string
    {
        return $this->earlyStartReason;
    }

    public function getEarlyStartMinutes(): int
    {
        return $this->earlyStartMinutes;
    }

    public function isStatutoryBreakWarningTriggered(): bool
    {
        return $this->statutoryBreakWarningTriggered;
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
        ?PunchState $physicalState = null,
        ?string $plannedShiftSummary = null,
        ?string $billingStartChoice = null,
        ?string $billingEndChoice = null,
        ?bool $spontaneousOvertimeWithoutBreak = null,
        ?string $spontaneousOvertimeReason = null,
        bool $updateEarlyStartReason = false,
        ?string $earlyStartReason = null,
        ?int $earlyStartMinutes = null,
    ): void {
        $resolvedPhysical = $physicalState ?? $newState;

        $this->status = $newState->status;
        $this->segmentsJson = array_map(
            static fn (TimeInterval $interval): array => $interval->toArray(),
            $newState->segments,
        );
        $this->breaksJson = array_map(
            static fn (TimeInterval $interval): array => $interval->toArray(),
            $newState->breaks,
        );
        $this->physicalSegmentsJson = array_map(
            static fn (TimeInterval $interval): array => $interval->toArray(),
            $resolvedPhysical->segments,
        );
        $this->physicalBreaksJson = array_map(
            static fn (TimeInterval $interval): array => $interval->toArray(),
            $resolvedPhysical->breaks,
        );
        $this->stampedBreakMinutes = $calculation->stampedBreakMinutes->toInt();
        $this->rawStampedBreakMinutes = $calculation->rawStampedBreakMinutes->toInt();
        $this->appliedBreakGraceMinutes = $calculation->appliedBreakGraceMinutes->toInt();
        $this->effectiveBreakMinutes = $calculation->effectiveBreakMinutes->toInt();
        $this->grossMinutes = $calculation->grossMinutes->toInt();
        $this->netMinutes = $calculation->netMinutes->toInt();

        if ($plannedShiftSummary !== null) {
            $this->plannedShiftSummary = $plannedShiftSummary;
        }
        if ($billingStartChoice !== null) {
            $this->billingStartChoice = $billingStartChoice;
        }
        if ($billingEndChoice !== null) {
            $this->billingEndChoice = $billingEndChoice;
        }
        if ($spontaneousOvertimeWithoutBreak !== null) {
            $this->spontaneousOvertimeWithoutBreak = $spontaneousOvertimeWithoutBreak;
        }
        if ($spontaneousOvertimeReason !== null) {
            $trimmedReason = trim($spontaneousOvertimeReason);
            $this->spontaneousOvertimeReason = $trimmedReason === '' ? null : $trimmedReason;
        }
        if ($updateEarlyStartReason) {
            $trimmedEarlyReason = $earlyStartReason !== null ? trim($earlyStartReason) : '';
            $this->earlyStartReason = $trimmedEarlyReason === '' ? null : $trimmedEarlyReason;
        }
        if ($earlyStartMinutes !== null) {
            $this->earlyStartMinutes = max(0, $earlyStartMinutes);
        }
        $this->spontaneousOvertimeMinutes = $calculation->spontaneousOvertimeMinutes;
        $this->statutoryBreakWarningTriggered = $calculation->statutoryBreakWarningTriggered;
        $this->updatedAt = $now;
    }

    /**
     * Adjusts ONLY billed work intervals within immutable physical presence bounds.
     * Physical segments/breaks are never altered and Four-Eyes pending confirmation is not triggered.
     *
     * @param list<TimeInterval> $adjustedSegments
     */
    public function applySameDayBillingAdjustment(
        array $adjustedSegments,
        TrackedWorkTimeResult $calculation,
        \DateTimeImmutable $now,
        ?string $billingStartChoice = null,
        ?string $billingEndChoice = null,
        ?int $earlyStartMinutes = null,
        bool $updateEarlyStartReason = false,
        ?string $earlyStartReason = null,
    ): void {
        $this->physicalSegmentsJson ??= $this->segmentsJson;
        $this->physicalBreaksJson ??= $this->breaksJson;

        $this->segmentsJson = array_map(
            static fn (TimeInterval $interval): array => $interval->toArray(),
            $adjustedSegments,
        );
        $this->stampedBreakMinutes = $calculation->stampedBreakMinutes->toInt();
        $this->rawStampedBreakMinutes = $calculation->rawStampedBreakMinutes->toInt();
        $this->appliedBreakGraceMinutes = $calculation->appliedBreakGraceMinutes->toInt();
        $this->effectiveBreakMinutes = $calculation->effectiveBreakMinutes->toInt();
        $this->grossMinutes = $calculation->grossMinutes->toInt();
        $this->netMinutes = $calculation->netMinutes->toInt();
        $this->spontaneousOvertimeMinutes = $calculation->spontaneousOvertimeMinutes;
        $this->statutoryBreakWarningTriggered = $calculation->statutoryBreakWarningTriggered;

        if ($billingStartChoice !== null) {
            $this->billingStartChoice = $billingStartChoice;
        }
        if ($billingEndChoice !== null) {
            $this->billingEndChoice = $billingEndChoice;
        }
        if ($earlyStartMinutes !== null) {
            $this->earlyStartMinutes = max(0, $earlyStartMinutes);
        }
        if ($updateEarlyStartReason) {
            $trimmedEarlyReason = $earlyStartReason !== null ? trim($earlyStartReason) : '';
            $this->earlyStartReason = $trimmedEarlyReason === '' ? null : $trimmedEarlyReason;
        }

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
        $this->rawStampedBreakMinutes = $calculation->rawStampedBreakMinutes->toInt();
        $this->appliedBreakGraceMinutes = $calculation->appliedBreakGraceMinutes->toInt();
        $this->effectiveBreakMinutes = $calculation->effectiveBreakMinutes->toInt();
        $this->grossMinutes = $calculation->grossMinutes->toInt();
        $this->netMinutes = $calculation->netMinutes->toInt();
        $this->statutoryBreakWarningTriggered = $calculation->statutoryBreakWarningTriggered;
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
