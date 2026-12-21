<?php

declare(strict_types=1);

namespace App\TimeTracking\Infrastructure\Persistence\Entity;

use App\Contracts\Security\EncryptedField;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\UserId;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Append-only immutable revision entry for every retroactive time tracking edit.
 */
#[ORM\Entity]
#[ORM\Table(name: 'time_record_revisions')]
#[ORM\Index(name: 'idx_time_record_revision_record', columns: ['time_record_id'])]
#[ORM\Index(name: 'idx_time_record_revision_facility_date', columns: ['facility_id', 'work_date'])]
class TimeRecordRevisionEntity
{
    public const string DECISION_CONFIRMED = 'confirmed';
    public const string DECISION_DISPUTED = 'disputed';
    public const string TYPE_RETROACTIVE_EDIT = 'retroactive_edit';
    public const string TYPE_EMPLOYEE_SAME_DAY_ADJUSTMENT = 'employee_same_day_adjustment';

    #[ORM\Id]
    #[ORM\Column(type: Types::STRING, length: 36)]
    private string $id;

    #[ORM\Column(name: 'time_record_id', type: Types::STRING, length: 36)]
    private string $timeRecordId;

    #[ORM\Column(name: 'facility_id', type: Types::STRING, length: 36)]
    private string $facilityId;

    #[ORM\Column(name: 'staff_id', type: Types::STRING, length: 36)]
    private string $staffId;

    #[ORM\Column(name: 'work_date', type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $workDate;

    #[ORM\Column(name: 'edited_by_user_id', type: Types::STRING, length: 36)]
    private string $editedByUserId;

    #[ORM\Column(name: 'edited_by_display_name', type: Types::STRING, length: 160)]
    private string $editedByDisplayName;

    #[ORM\Column(name: 'edited_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $editedAt;

    #[ORM\Column(name: 'reason', type: Types::TEXT)]
    #[EncryptedField]
    private string $reason;

    #[ORM\Column(name: 'previous_snapshot_json', type: Types::TEXT, nullable: true)]
    #[EncryptedField]
    private ?string $previousSnapshotJson;

    #[ORM\Column(name: 'new_snapshot_json', type: Types::TEXT)]
    #[EncryptedField]
    private string $newSnapshotJson;

    #[ORM\Column(name: 'employee_decision', type: Types::STRING, length: 32, nullable: true)]
    private ?string $employeeDecision = null;

    #[ORM\Column(name: 'employee_decision_note', type: Types::TEXT, nullable: true)]
    #[EncryptedField]
    private ?string $employeeDecisionNote = null;

    #[ORM\Column(name: 'employee_decided_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $employeeDecidedAt = null;

    #[ORM\Column(name: 'revision_type', type: Types::STRING, length: 40, options: ['default' => self::TYPE_RETROACTIVE_EDIT])]
    private string $revisionType = self::TYPE_RETROACTIVE_EDIT;

    /**
     * @param array<string, mixed>|null $previousSnapshotJson
     * @param array<string, mixed>      $newSnapshotJson
     */
    public function __construct(
        string $id,
        string $timeRecordId,
        FacilityId $facilityId,
        StaffId $staffId,
        \DateTimeImmutable $workDate,
        UserId $editedByUserId,
        string $editedByDisplayName,
        \DateTimeImmutable $editedAt,
        string $reason,
        ?array $previousSnapshotJson,
        array $newSnapshotJson,
        string $revisionType = self::TYPE_RETROACTIVE_EDIT,
    ) {
        $trimmedReason = trim($reason);
        if ($trimmedReason === '') {
            throw new \InvalidArgumentException('Revision reason must not be empty.');
        }

        if ($revisionType !== self::TYPE_RETROACTIVE_EDIT && $revisionType !== self::TYPE_EMPLOYEE_SAME_DAY_ADJUSTMENT) {
            throw new \InvalidArgumentException(sprintf('Invalid revision type "%s".', $revisionType));
        }

        $this->id = $id;
        $this->timeRecordId = $timeRecordId;
        $this->facilityId = $facilityId->toString();
        $this->staffId = $staffId->toString();
        $this->workDate = $workDate->setTime(0, 0, 0);
        $this->editedByUserId = $editedByUserId->toString();
        $this->editedByDisplayName = trim($editedByDisplayName);
        $this->editedAt = $editedAt;
        $this->reason = $trimmedReason;
        $this->previousSnapshotJson = $previousSnapshotJson !== null
            ? json_encode($previousSnapshotJson, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)
            : null;
        $this->newSnapshotJson = json_encode($newSnapshotJson, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $this->revisionType = $revisionType;
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getTimeRecordId(): string
    {
        return $this->timeRecordId;
    }

    public function getFacilityId(): FacilityId
    {
        return FacilityId::fromString($this->facilityId);
    }

    public function getStaffId(): StaffId
    {
        return StaffId::fromString($this->staffId);
    }

    public function getWorkDate(): \DateTimeImmutable
    {
        return $this->workDate;
    }

    public function getEditedByUserId(): UserId
    {
        return UserId::fromString($this->editedByUserId);
    }

    public function getEditedByDisplayName(): string
    {
        return $this->editedByDisplayName;
    }

    public function getEditedAt(): \DateTimeImmutable
    {
        return $this->editedAt;
    }

    public function getReason(): string
    {
        return $this->reason;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getPreviousSnapshotJson(): ?array
    {
        if ($this->previousSnapshotJson === null || $this->previousSnapshotJson === '') {
            return null;
        }

        $decoded = json_decode($this->previousSnapshotJson, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            return null;
        }

        /** @var array<string, mixed> $result */
        $result = $decoded;

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    public function getNewSnapshotJson(): array
    {
        if ($this->newSnapshotJson === '') {
            return [];
        }

        $decoded = json_decode($this->newSnapshotJson, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            return [];
        }

        /** @var array<string, mixed> $result */
        $result = $decoded;

        return $result;
    }

    public function getEmployeeDecision(): ?string
    {
        return $this->employeeDecision;
    }

    public function getEmployeeDecisionNote(): ?string
    {
        return $this->employeeDecisionNote;
    }

    public function getEmployeeDecidedAt(): ?\DateTimeImmutable
    {
        return $this->employeeDecidedAt;
    }

    public function getRevisionType(): string
    {
        return $this->revisionType;
    }

    public function isEmployeeSameDayAdjustment(): bool
    {
        return $this->revisionType === self::TYPE_EMPLOYEE_SAME_DAY_ADJUSTMENT;
    }

    public function recordEmployeeDecision(
        string $decision,
        ?string $note,
        \DateTimeImmutable $decidedAt,
    ): void {
        if ($decision !== self::DECISION_CONFIRMED && $decision !== self::DECISION_DISPUTED) {
            throw new \InvalidArgumentException(sprintf('Invalid employee revision decision "%s".', $decision));
        }

        if ($this->employeeDecision === self::DECISION_CONFIRMED) {
            throw new \LogicException('A confirmed revision decision cannot be overwritten.');
        }

        $this->employeeDecision = $decision;
        $this->employeeDecisionNote = $note !== null && trim($note) !== '' ? trim($note) : null;
        $this->employeeDecidedAt = $decidedAt;
    }
}
