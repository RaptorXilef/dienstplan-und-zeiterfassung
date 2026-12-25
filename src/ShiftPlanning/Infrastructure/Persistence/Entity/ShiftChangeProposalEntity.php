<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Infrastructure\Persistence\Entity;

use App\Contracts\Security\EncryptedField;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\UserId;
use App\ShiftPlanning\Domain\ChangeProposal\ShiftChangeProposalStatus;
use App\ShiftPlanning\Domain\ChangeProposal\ShiftChangeProposalType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * @phpstan-type ShiftBlockJson array{start_hour: int, start_minute: int, end_hour: int, end_minute: int}
 */
#[ORM\Entity]
#[ORM\Table(name: 'shift_change_proposals')]
#[ORM\Index(name: 'idx_shift_change_facility_status', columns: ['facility_id', 'status'])]
#[ORM\Index(name: 'idx_shift_change_facility_date', columns: ['facility_id', 'work_date'])]
#[ORM\Index(name: 'idx_shift_change_facility_initiator', columns: ['facility_id', 'initiator_staff_id'])]
#[ORM\Index(name: 'idx_shift_change_facility_partner', columns: ['facility_id', 'partner_staff_id'])]
class ShiftChangeProposalEntity
{
    #[ORM\Id]
    #[ORM\Column(type: Types::STRING, length: 36)]
    private string $id;

    #[ORM\Column(name: 'facility_id', type: Types::STRING, length: 36)]
    private string $facilityId;

    #[ORM\Column(name: 'work_date', type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $workDate;

    #[ORM\Column(name: 'partner_work_date', type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $partnerWorkDate = null;

    #[ORM\Column(name: 'type', type: Types::STRING, length: 32, enumType: ShiftChangeProposalType::class)]
    private ShiftChangeProposalType $type;

    #[ORM\Column(name: 'status', type: Types::STRING, length: 32, enumType: ShiftChangeProposalStatus::class)]
    private ShiftChangeProposalStatus $status;

    #[ORM\Column(name: 'initiator_staff_id', type: Types::STRING, length: 36)]
    private string $initiatorStaffId;

    #[ORM\Column(name: 'initiator_user_id', type: Types::STRING, length: 36)]
    private string $initiatorUserId;

    #[ORM\Column(name: 'partner_staff_id', type: Types::STRING, length: 36, nullable: true)]
    private ?string $partnerStaffId;

    #[ORM\Column(name: 'initiator_original_summary', type: Types::STRING, length: 160)]
    private string $initiatorOriginalSummary;

    /** @var ShiftBlockJson */
    #[ORM\Column(name: 'initiator_proposed_block1_json', type: Types::JSON)]
    private array $initiatorProposedBlock1Json;

    /** @var ?ShiftBlockJson */
    #[ORM\Column(name: 'initiator_proposed_block2_json', type: Types::JSON, nullable: true)]
    private ?array $initiatorProposedBlock2Json;

    #[ORM\Column(name: 'partner_original_summary', type: Types::STRING, length: 160, nullable: true)]
    private ?string $partnerOriginalSummary;

    /** @var ?ShiftBlockJson */
    #[ORM\Column(name: 'partner_proposed_block1_json', type: Types::JSON, nullable: true)]
    private ?array $partnerProposedBlock1Json;

    /** @var ?ShiftBlockJson */
    #[ORM\Column(name: 'partner_proposed_block2_json', type: Types::JSON, nullable: true)]
    private ?array $partnerProposedBlock2Json;

    #[ORM\Column(name: 'reason', type: Types::TEXT, nullable: true)]
    #[EncryptedField]
    private ?string $reason;

    #[ORM\Column(name: 'initiator_accepted_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $initiatorAcceptedAt;

    #[ORM\Column(name: 'partner_accepted_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $partnerAcceptedAt = null;

    #[ORM\Column(name: 'partner_accepted_by_user_id', type: Types::STRING, length: 36, nullable: true)]
    private ?string $partnerAcceptedByUserId = null;

    #[ORM\Column(name: 'approved_by_user_id', type: Types::STRING, length: 36, nullable: true)]
    private ?string $approvedByUserId = null;

    #[ORM\Column(name: 'approved_by_display_name', type: Types::STRING, length: 160, nullable: true)]
    private ?string $approvedByDisplayName = null;

    #[ORM\Column(name: 'decision_reason', type: Types::TEXT, nullable: true)]
    #[EncryptedField]
    private ?string $decisionReason = null;

    #[ORM\Column(name: 'decided_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $decidedAt = null;

    #[ORM\Column(name: 'coverage_warning_summary', type: Types::TEXT, nullable: true)]
    #[EncryptedField]
    private ?string $coverageWarningSummary;

    #[ORM\Column(name: 'proposed_initiator_start_time', type: Types::STRING, length: 5, nullable: true)]
    private ?string $proposedInitiatorStartTime = null;

    #[ORM\Column(name: 'proposed_initiator_end_time', type: Types::STRING, length: 5, nullable: true)]
    private ?string $proposedInitiatorEndTime = null;

    #[ORM\Column(name: 'proposed_partner_start_time', type: Types::STRING, length: 5, nullable: true)]
    private ?string $proposedPartnerStartTime = null;

    #[ORM\Column(name: 'proposed_partner_end_time', type: Types::STRING, length: 5, nullable: true)]
    private ?string $proposedPartnerEndTime = null;

    #[ORM\Column(name: 'time_adjustment_requested', type: Types::BOOLEAN, options: ['default' => false])]
    private bool $timeAdjustmentRequested = false;

    #[ORM\Column(name: 'initiator_original_duration_minutes', type: Types::INTEGER, nullable: true)]
    private ?int $initiatorOriginalDurationMinutes = null;

    #[ORM\Column(name: 'partner_original_duration_minutes', type: Types::INTEGER, nullable: true)]
    private ?int $partnerOriginalDurationMinutes = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    public function __construct(
        string $id,
        FacilityId $facilityId,
        \DateTimeImmutable $workDate,
        ShiftChangeProposalType $type,
        ShiftChangeProposalStatus $initialStatus,
        StaffId $initiatorStaffId,
        UserId $initiatorUserId,
        ?StaffId $partnerStaffId,
        string $initiatorOriginalSummary,
        ShiftBlockRecord $initiatorProposedBlock1,
        ?ShiftBlockRecord $initiatorProposedBlock2,
        ?string $partnerOriginalSummary,
        ?ShiftBlockRecord $partnerProposedBlock1,
        ?ShiftBlockRecord $partnerProposedBlock2,
        ?string $reason,
        ?string $coverageWarningSummary,
        \DateTimeImmutable $createdAt,
        ?\DateTimeImmutable $partnerWorkDate = null,
        ?string $proposedInitiatorStartTime = null,
        ?string $proposedInitiatorEndTime = null,
        ?string $proposedPartnerStartTime = null,
        ?string $proposedPartnerEndTime = null,
        bool $timeAdjustmentRequested = false,
        ?int $initiatorOriginalDurationMinutes = null,
        ?int $partnerOriginalDurationMinutes = null,
    ) {
        $this->id = $id;
        $this->facilityId = $facilityId->toString();
        $this->workDate = $workDate->setTime(0, 0, 0);
        $this->partnerWorkDate = $partnerWorkDate?->setTime(0, 0, 0);
        $this->type = $type;
        $this->status = $initialStatus;
        $this->initiatorStaffId = $initiatorStaffId->toString();
        $this->initiatorUserId = $initiatorUserId->toString();
        $this->partnerStaffId = $partnerStaffId?->toString();
        $this->initiatorOriginalSummary = mb_substr(trim($initiatorOriginalSummary), 0, 160);
        $this->initiatorProposedBlock1Json = self::encodeBlock($initiatorProposedBlock1);
        $this->initiatorProposedBlock2Json = $initiatorProposedBlock2 !== null ? self::encodeBlock($initiatorProposedBlock2) : null;
        $trimmedPartnerSummary = $partnerOriginalSummary !== null ? trim($partnerOriginalSummary) : '';
        $this->partnerOriginalSummary = $trimmedPartnerSummary !== '' ? mb_substr($trimmedPartnerSummary, 0, 160) : null;
        $this->partnerProposedBlock1Json = $partnerProposedBlock1 !== null ? self::encodeBlock($partnerProposedBlock1) : null;
        $this->partnerProposedBlock2Json = $partnerProposedBlock2 !== null ? self::encodeBlock($partnerProposedBlock2) : null;
        $trimmedReason = $reason !== null ? trim($reason) : '';
        $this->reason = $trimmedReason !== '' ? $trimmedReason : null;
        $this->initiatorAcceptedAt = $createdAt;
        $trimmedWarning = $coverageWarningSummary !== null ? trim($coverageWarningSummary) : '';
        $this->coverageWarningSummary = $trimmedWarning !== '' ? $trimmedWarning : null;
        $this->proposedInitiatorStartTime = $proposedInitiatorStartTime !== null && trim($proposedInitiatorStartTime) !== '' ? trim($proposedInitiatorStartTime) : null;
        $this->proposedInitiatorEndTime = $proposedInitiatorEndTime !== null && trim($proposedInitiatorEndTime) !== '' ? trim($proposedInitiatorEndTime) : null;
        $this->proposedPartnerStartTime = $proposedPartnerStartTime !== null && trim($proposedPartnerStartTime) !== '' ? trim($proposedPartnerStartTime) : null;
        $this->proposedPartnerEndTime = $proposedPartnerEndTime !== null && trim($proposedPartnerEndTime) !== '' ? trim($proposedPartnerEndTime) : null;
        $this->timeAdjustmentRequested = $timeAdjustmentRequested;
        $this->initiatorOriginalDurationMinutes = $initiatorOriginalDurationMinutes;
        $this->partnerOriginalDurationMinutes = $partnerOriginalDurationMinutes;
        $this->createdAt = $createdAt;
    }

    public function acceptByPartnerAndApprove(
        UserId $partnerUserId,
        string $partnerDisplayName,
        \DateTimeImmutable $decidedAt,
        ?string $updatedCoverageWarningSummary,
    ): void {
        if ($this->type !== ShiftChangeProposalType::ShiftSwap || $this->status !== ShiftChangeProposalStatus::PendingPartner) {
            throw new \InvalidArgumentException('Nur offene Diensttausche koennen vom Tauschpartner bestaetigt werden.');
        }

        $this->status = ShiftChangeProposalStatus::Approved;
        $this->partnerAcceptedAt = $decidedAt;
        $this->partnerAcceptedByUserId = $partnerUserId->toString();
        $this->approvedByUserId = $partnerUserId->toString();
        $this->approvedByDisplayName = trim($partnerDisplayName);
        $this->decisionReason = 'Zustimmung beider Mitarbeitenden';
        $this->decidedAt = $decidedAt;
        $trimmedWarning = $updatedCoverageWarningSummary !== null ? trim($updatedCoverageWarningSummary) : '';
        $this->coverageWarningSummary = $trimmedWarning !== '' ? $trimmedWarning : null;
    }

    public function acceptByPartnerPendingApproval(
        UserId $partnerUserId,
        \DateTimeImmutable $acceptedAt,
        ?string $updatedCoverageWarningSummary,
    ): void {
        if ($this->type !== ShiftChangeProposalType::ShiftSwap || $this->status !== ShiftChangeProposalStatus::PendingPartner) {
            throw new \InvalidArgumentException('Nur offene Diensttausche koennen vom Tauschpartner bestaetigt werden.');
        }

        $this->status = ShiftChangeProposalStatus::PendingApproval;
        $this->partnerAcceptedAt = $acceptedAt;
        $this->partnerAcceptedByUserId = $partnerUserId->toString();
        $trimmedWarning = $updatedCoverageWarningSummary !== null ? trim($updatedCoverageWarningSummary) : '';
        $this->coverageWarningSummary = $trimmedWarning !== '' ? $trimmedWarning : null;
    }

    public function approveByPlannerOrManager(
        UserId $approverUserId,
        string $approverDisplayName,
        \DateTimeImmutable $decidedAt,
        ?string $decisionReason,
        ?string $updatedCoverageWarningSummary,
    ): void {
        if (!$this->status->isOpen()) {
            throw new \InvalidArgumentException('Nur offene Aenderungsvorschlaege koennen bestaetigt werden.');
        }

        $this->status = ShiftChangeProposalStatus::Approved;
        $this->approvedByUserId = $approverUserId->toString();
        $this->approvedByDisplayName = trim($approverDisplayName);
        $trimmedReason = $decisionReason !== null ? trim($decisionReason) : '';
        $this->decisionReason = $trimmedReason !== '' ? $trimmedReason : null;
        $this->decidedAt = $decidedAt;
        $trimmedWarning = $updatedCoverageWarningSummary !== null ? trim($updatedCoverageWarningSummary) : '';
        $this->coverageWarningSummary = $trimmedWarning !== '' ? $trimmedWarning : null;
    }

    public function reject(
        UserId $deciderUserId,
        string $deciderDisplayName,
        \DateTimeImmutable $decidedAt,
        ?string $decisionReason,
    ): void {
        if (!$this->status->isOpen()) {
            throw new \InvalidArgumentException('Nur offene Aenderungsvorschlaege koennen abgelehnt werden.');
        }

        $this->status = ShiftChangeProposalStatus::Rejected;
        $this->approvedByUserId = $deciderUserId->toString();
        $this->approvedByDisplayName = trim($deciderDisplayName);
        $trimmedReason = $decisionReason !== null ? trim($decisionReason) : '';
        $this->decisionReason = $trimmedReason !== '' ? $trimmedReason : null;
        $this->decidedAt = $decidedAt;
    }

    public function cancel(\DateTimeImmutable $cancelledAt): void
    {
        if (!$this->status->isOpen()) {
            throw new \InvalidArgumentException('Nur offene Aenderungsvorschlaege koennen zurueckgezogen werden.');
        }

        $this->status = ShiftChangeProposalStatus::Cancelled;
        $this->decidedAt = $cancelledAt;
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

    public function getWorkDate(): \DateTimeImmutable
    {
        return $this->workDate;
    }

    public function getWorkDateIso(): string
    {
        return $this->workDate->format('Y-m-d');
    }

    public function getPartnerWorkDate(): ?\DateTimeImmutable
    {
        return $this->partnerWorkDate;
    }

    public function getEffectivePartnerWorkDate(): \DateTimeImmutable
    {
        return $this->partnerWorkDate ?? $this->workDate;
    }

    public function getPartnerWorkDateIso(): ?string
    {
        return $this->partnerWorkDate?->format('Y-m-d');
    }

    public function getType(): ShiftChangeProposalType
    {
        return $this->type;
    }

    public function getStatus(): ShiftChangeProposalStatus
    {
        return $this->status;
    }

    public function getInitiatorStaffId(): StaffId
    {
        return StaffId::fromString($this->initiatorStaffId);
    }

    public function getInitiatorStaffIdString(): string
    {
        return $this->initiatorStaffId;
    }

    public function getInitiatorUserId(): UserId
    {
        return UserId::fromString($this->initiatorUserId);
    }

    public function getPartnerStaffId(): ?StaffId
    {
        return $this->partnerStaffId !== null ? StaffId::fromString($this->partnerStaffId) : null;
    }

    public function getPartnerStaffIdString(): ?string
    {
        return $this->partnerStaffId;
    }

    public function getInitiatorOriginalSummary(): string
    {
        return $this->initiatorOriginalSummary;
    }

    public function getInitiatorProposedBlock1(): ShiftBlockRecord
    {
        return self::decodeBlock($this->initiatorProposedBlock1Json);
    }

    public function getInitiatorProposedBlock2(): ?ShiftBlockRecord
    {
        return $this->initiatorProposedBlock2Json !== null ? self::decodeBlock($this->initiatorProposedBlock2Json) : null;
    }

    public function getPartnerOriginalSummary(): ?string
    {
        return $this->partnerOriginalSummary;
    }

    public function getPartnerProposedBlock1(): ?ShiftBlockRecord
    {
        return $this->partnerProposedBlock1Json !== null ? self::decodeBlock($this->partnerProposedBlock1Json) : null;
    }

    public function getPartnerProposedBlock2(): ?ShiftBlockRecord
    {
        return $this->partnerProposedBlock2Json !== null ? self::decodeBlock($this->partnerProposedBlock2Json) : null;
    }

    public function getReason(): ?string
    {
        return $this->reason;
    }

    public function getInitiatorAcceptedAt(): \DateTimeImmutable
    {
        return $this->initiatorAcceptedAt;
    }

    public function getPartnerAcceptedAt(): ?\DateTimeImmutable
    {
        return $this->partnerAcceptedAt;
    }

    public function getPartnerAcceptedByUserId(): ?UserId
    {
        return $this->partnerAcceptedByUserId !== null ? UserId::fromString($this->partnerAcceptedByUserId) : null;
    }

    public function getApprovedByUserId(): ?UserId
    {
        return $this->approvedByUserId !== null ? UserId::fromString($this->approvedByUserId) : null;
    }

    public function getApprovedByDisplayName(): ?string
    {
        return $this->approvedByDisplayName;
    }

    public function getDecisionReason(): ?string
    {
        return $this->decisionReason;
    }

    public function getDecidedAt(): ?\DateTimeImmutable
    {
        return $this->decidedAt;
    }

    public function getCoverageWarningSummary(): ?string
    {
        return $this->coverageWarningSummary;
    }

    public function getProposedInitiatorStartTime(): ?string
    {
        return $this->proposedInitiatorStartTime;
    }

    public function getProposedInitiatorEndTime(): ?string
    {
        return $this->proposedInitiatorEndTime;
    }

    public function getProposedPartnerStartTime(): ?string
    {
        return $this->proposedPartnerStartTime;
    }

    public function getProposedPartnerEndTime(): ?string
    {
        return $this->proposedPartnerEndTime;
    }

    public function hasTimeAdjustmentRequested(): bool
    {
        return $this->timeAdjustmentRequested;
    }

    public function getInitiatorOriginalDurationMinutes(): ?int
    {
        return $this->initiatorOriginalDurationMinutes;
    }

    public function getPartnerOriginalDurationMinutes(): ?int
    {
        return $this->partnerOriginalDurationMinutes;
    }

    public function getDurationDeltaMinutes(): ?int
    {
        if ($this->initiatorOriginalDurationMinutes === null || $this->partnerOriginalDurationMinutes === null) {
            return null;
        }

        return abs($this->initiatorOriginalDurationMinutes - $this->partnerOriginalDurationMinutes);
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    /**
     * @return ShiftBlockJson
     */
    private static function encodeBlock(ShiftBlockRecord $block): array
    {
        return [
            'start_hour' => $block->startHour,
            'start_minute' => $block->startMinute,
            'end_hour' => $block->endHour,
            'end_minute' => $block->endMinute,
        ];
    }

    /**
     * @param ShiftBlockJson $data
     */
    private static function decodeBlock(array $data): ShiftBlockRecord
    {
        return new ShiftBlockRecord(
            startHour: $data['start_hour'],
            startMinute: $data['start_minute'],
            endHour: $data['end_hour'],
            endMinute: $data['end_minute'],
        );
    }
}
