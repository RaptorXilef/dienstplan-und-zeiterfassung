<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Infrastructure\Persistence\Entity;

use App\AbsenceRequests\Domain\AbsenceEmployeeConfirmationStatus;
use App\AbsenceRequests\Domain\AbsenceRequestStatus;
use App\AbsenceRequests\Domain\AbsenceRequestType;
use App\Contracts\Security\EncryptedField;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\TimeOfDay;
use App\SharedKernel\Domain\TimeRange;
use App\SharedKernel\Domain\UserId;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'absence_requests')]
#[ORM\Index(name: 'idx_absence_request_facility_status', columns: ['facility_id', 'status'])]
#[ORM\Index(name: 'idx_absence_request_facility_dates', columns: ['facility_id', 'start_date', 'end_date'])]
#[ORM\Index(name: 'idx_absence_request_facility_staff', columns: ['facility_id', 'staff_id'])]
#[ORM\Index(name: 'idx_absence_request_emp_confirm', columns: ['facility_id', 'staff_id', 'employee_confirmation_status'])]
class AbsenceRequestEntity
{
    #[ORM\Id]
    #[ORM\Column(type: Types::STRING, length: 36)]
    private string $id;

    #[ORM\Column(name: 'facility_id', type: Types::STRING, length: 36)]
    private string $facilityId;

    #[ORM\Column(name: 'staff_id', type: Types::STRING, length: 36)]
    private string $staffId;

    #[ORM\Column(name: 'requested_by_user_id', type: Types::STRING, length: 36)]
    private string $requestedByUserId;

    #[ORM\Column(name: 'type', type: Types::STRING, length: 40, enumType: AbsenceRequestType::class)]
    private AbsenceRequestType $type;

    #[ORM\Column(name: 'custom_code', type: Types::STRING, length: 32, nullable: true)]
    private ?string $customCode = null;

    #[ORM\Column(name: 'custom_code_label', type: Types::STRING, length: 100, nullable: true)]
    private ?string $customCodeLabel = null;

    #[ORM\Column(name: 'start_date', type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $startDate;

    #[ORM\Column(name: 'end_date', type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $endDate;

    #[ORM\Column(name: 'start_hour', type: Types::SMALLINT, nullable: true)]
    private ?int $startHour;

    #[ORM\Column(name: 'start_minute', type: Types::SMALLINT, nullable: true)]
    private ?int $startMinute;

    #[ORM\Column(name: 'end_hour', type: Types::SMALLINT, nullable: true)]
    private ?int $endHour;

    #[ORM\Column(name: 'end_minute', type: Types::SMALLINT, nullable: true)]
    private ?int $endMinute;

    #[ORM\Column(name: 'employee_note', type: Types::TEXT, nullable: true)]
    #[EncryptedField]
    private ?string $employeeNote;

    #[ORM\Column(name: 'status', type: Types::STRING, length: 24, enumType: AbsenceRequestStatus::class)]
    private AbsenceRequestStatus $status;

    #[ORM\Column(name: 'quota_exceeded_at_submission', type: Types::BOOLEAN, options: ['default' => false])]
    private bool $quotaExceededAtSubmission;

    #[ORM\Column(name: 'quota_warning_summary', type: Types::TEXT, nullable: true)]
    #[EncryptedField]
    private ?string $quotaWarningSummary;

    #[ORM\Column(name: 'decided_by_user_id', type: Types::STRING, length: 36, nullable: true)]
    private ?string $decidedByUserId = null;

    #[ORM\Column(name: 'decided_by_display_name', type: Types::STRING, length: 160, nullable: true)]
    private ?string $decidedByDisplayName = null;

    #[ORM\Column(name: 'decision_reason', type: Types::TEXT, nullable: true)]
    #[EncryptedField]
    private ?string $decisionReason = null;

    #[ORM\Column(name: 'decided_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $decidedAt = null;

    #[ORM\Column(name: 'cancellation_requested_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $cancellationRequestedAt = null;

    #[ORM\Column(name: 'cancellation_reason', type: Types::TEXT, nullable: true)]
    #[EncryptedField]
    private ?string $cancellationReason = null;

    #[ORM\Column(name: 'cancellation_decided_by_user_id', type: Types::STRING, length: 36, nullable: true)]
    private ?string $cancellationDecidedByUserId = null;

    #[ORM\Column(name: 'cancellation_decided_by_display_name', type: Types::STRING, length: 160, nullable: true)]
    private ?string $cancellationDecidedByDisplayName = null;

    #[ORM\Column(name: 'cancellation_decision_reason', type: Types::TEXT, nullable: true)]
    #[EncryptedField]
    private ?string $cancellationDecisionReason = null;

    #[ORM\Column(name: 'cancellation_decided_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $cancellationDecidedAt = null;

    #[ORM\Column(name: 'recorded_by_management', type: Types::BOOLEAN, options: ['default' => false])]
    private bool $recordedByManagement = false;

    #[ORM\Column(name: 'employee_confirmation_status', type: Types::STRING, length: 32, enumType: AbsenceEmployeeConfirmationStatus::class, options: ['default' => 'not_required'])]
    private AbsenceEmployeeConfirmationStatus $employeeConfirmationStatus = AbsenceEmployeeConfirmationStatus::NotRequired;

    #[ORM\Column(name: 'employee_confirmed_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $employeeConfirmedAt = null;

    #[ORM\Column(name: 'employee_confirmation_note', type: Types::TEXT, nullable: true)]
    #[EncryptedField]
    private ?string $employeeConfirmationNote = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    public function __construct(
        string $id,
        FacilityId $facilityId,
        StaffId $staffId,
        UserId $requestedByUserId,
        AbsenceRequestType $type,
        \DateTimeImmutable $startDate,
        \DateTimeImmutable $endDate,
        ?int $startHour = null,
        ?int $startMinute = null,
        ?int $endHour = null,
        ?int $endMinute = null,
        ?string $employeeNote = null,
        bool $quotaExceededAtSubmission = false,
        ?string $quotaWarningSummary = null,
        ?\DateTimeImmutable $createdAt = null,
        ?string $customCode = null,
        ?string $customCodeLabel = null,
    ) {
        $normalizedStart = $startDate->setTime(0, 0, 0);
        $normalizedEnd = $endDate->setTime(0, 0, 0);
        if ($normalizedEnd < $normalizedStart) {
            throw new \InvalidArgumentException('Das Enddatum darf nicht vor dem Startdatum liegen.');
        }

        if ($type === AbsenceRequestType::CustomCode) {
            $trimmedCustomCode = $customCode !== null ? trim($customCode) : '';
            $trimmedCustomLabel = $customCodeLabel !== null ? trim($customCodeLabel) : '';
            if ($trimmedCustomCode === '' || mb_strlen($trimmedCustomCode) > 32) {
                throw new \InvalidArgumentException('Fuer einen Antrag mit eigener Code-Vorlage muss ein gueltiges Kuerzel (1-32 Zeichen) angegeben werden.');
            }
            if ($trimmedCustomLabel === '' || mb_strlen($trimmedCustomLabel) > 100) {
                throw new \InvalidArgumentException('Fuer einen Antrag mit eigener Code-Vorlage muss eine gueltige Bezeichnung (1-100 Zeichen) angegeben werden.');
            }
            $customCode = $trimmedCustomCode;
            $customCodeLabel = $trimmedCustomLabel;
        } else {
            $customCode = null;
            $customCodeLabel = null;
        }

        if ($type === AbsenceRequestType::OvertimeReductionHourly) {
            if ($startHour === null || $startMinute === null || $endHour === null || $endMinute === null) {
                throw new \InvalidArgumentException('Fuer stundenweisen Mehrzeitabbau muessen Start- und Enduhrzeit angegeben werden.');
            }

            $range = new TimeRange(
                start: new TimeOfDay($startHour, $startMinute),
                end: new TimeOfDay($endHour, $endMinute),
            );
            if (!$range->isValid()) {
                throw new \InvalidArgumentException('Die Enduhrzeit fuer stundenweisen Mehrzeitabbau muss nach der Startuhrzeit liegen.');
            }
        } else {
            $startHour = null;
            $startMinute = null;
            $endHour = null;
            $endMinute = null;
        }

        $this->id = $id;
        $this->facilityId = $facilityId->toString();
        $this->staffId = $staffId->toString();
        $this->requestedByUserId = $requestedByUserId->toString();
        $this->type = $type;
        $this->customCode = $customCode;
        $this->customCodeLabel = $customCodeLabel;
        $this->startDate = $normalizedStart;
        $this->endDate = $normalizedEnd;
        $this->startHour = $startHour;
        $this->startMinute = $startMinute;
        $this->endHour = $endHour;
        $this->endMinute = $endMinute;
        $trimmedNote = $employeeNote !== null ? trim($employeeNote) : '';
        $this->employeeNote = $trimmedNote !== '' ? $trimmedNote : null;
        $this->status = AbsenceRequestStatus::Pending;
        $this->quotaExceededAtSubmission = $quotaExceededAtSubmission;
        $trimmedWarning = $quotaWarningSummary !== null ? trim($quotaWarningSummary) : '';
        $this->quotaWarningSummary = $trimmedWarning !== '' ? $trimmedWarning : null;
        $this->createdAt = $createdAt ?? new \DateTimeImmutable('now');
    }

    public function markRecordedByManagement(
        UserId $actorUserId,
        string $actorDisplayName,
        \DateTimeImmutable $recordedAt,
        AbsenceEmployeeConfirmationStatus $confirmationStatus,
        ?string $decisionReason = null,
    ): void {
        if ($this->status !== AbsenceRequestStatus::Pending) {
            throw new \InvalidArgumentException('Nur neu angelegte Eintraege koennen als Leitungs-Direkteintragung markiert werden.');
        }

        $this->status = AbsenceRequestStatus::Approved;
        $this->decidedByUserId = $actorUserId->toString();
        $this->decidedByDisplayName = trim($actorDisplayName);
        $trimmedReason = $decisionReason !== null ? trim($decisionReason) : '';
        $this->decisionReason = $trimmedReason !== '' ? $trimmedReason : null;
        $this->decidedAt = $recordedAt;
        $this->recordedByManagement = true;
        $this->employeeConfirmationStatus = $confirmationStatus;
        $this->employeeConfirmedAt = null;
        $this->employeeConfirmationNote = null;
    }

    public function confirmByEmployee(\DateTimeImmutable $confirmedAt): void
    {
        if (!$this->recordedByManagement) {
            throw new \InvalidArgumentException('Nur direkt von der Leitung eingetragene Abwesenheiten koennen im Vier-Augen-Prinzip bestaetigt werden.');
        }

        if (!$this->employeeConfirmationStatus->requiresAction()) {
            throw new \InvalidArgumentException('Fuer diese Abwesenheit liegt keine offene Bestaetigungsanfrage vor.');
        }

        $this->employeeConfirmationStatus = AbsenceEmployeeConfirmationStatus::Confirmed;
        $this->employeeConfirmedAt = $confirmedAt;
        $this->employeeConfirmationNote = null;
    }

    public function disputeByEmployee(?string $note, \DateTimeImmutable $disputedAt): void
    {
        if (!$this->recordedByManagement) {
            throw new \InvalidArgumentException('Nur direkt von der Leitung eingetragene Abwesenheiten koennen im Vier-Augen-Prinzip rueckgefragt werden.');
        }

        if (!$this->employeeConfirmationStatus->requiresAction()) {
            throw new \InvalidArgumentException('Fuer diese Abwesenheit liegt keine offene Bestaetigungsanfrage vor.');
        }

        $trimmed = $note !== null ? trim($note) : '';
        if (mb_strlen($trimmed) > 500) {
            throw new \InvalidArgumentException('Die Rueckfrage-Notiz darf maximal 500 Zeichen enthalten.');
        }

        $this->employeeConfirmationStatus = AbsenceEmployeeConfirmationStatus::Disputed;
        $this->employeeConfirmedAt = $disputedAt;
        $this->employeeConfirmationNote = $trimmed !== '' ? $trimmed : null;
    }

    public function approve(
        ?UserId $decidedByUserId,
        string $decidedByDisplayName,
        \DateTimeImmutable $decidedAt,
        ?string $decisionReason = null,
    ): void {
        if ($this->status !== AbsenceRequestStatus::Pending) {
            throw new \InvalidArgumentException('Nur offene Antraege koennen genehmigt werden.');
        }

        $this->status = AbsenceRequestStatus::Approved;
        $this->decidedByUserId = $decidedByUserId?->toString();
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
        if ($this->status !== AbsenceRequestStatus::Pending) {
            throw new \InvalidArgumentException('Nur offene Antraege koennen abgelehnt werden.');
        }

        $this->status = AbsenceRequestStatus::Rejected;
        $this->decidedByUserId = $decidedByUserId->toString();
        $this->decidedByDisplayName = trim($decidedByDisplayName);
        $trimmedReason = $decisionReason !== null ? trim($decisionReason) : '';
        $this->decisionReason = $trimmedReason !== '' ? $trimmedReason : null;
        $this->decidedAt = $decidedAt;
    }

    public function cancel(\DateTimeImmutable $cancelledAt): void
    {
        if ($this->status !== AbsenceRequestStatus::Pending) {
            throw new \InvalidArgumentException('Nur offene Antraege koennen zurueckgezogen werden.');
        }

        $this->status = AbsenceRequestStatus::Cancelled;
        $this->decidedAt = $cancelledAt;
    }

    public function cancelDueToSickLeave(
        \DateTimeImmutable $cancelledAt,
        string $reason,
        string $decidedByDisplayName = 'System (Krankmeldung)',
    ): void {
        if (!in_array($this->status, [
            AbsenceRequestStatus::Pending,
            AbsenceRequestStatus::Approved,
            AbsenceRequestStatus::CancellationRequested,
        ], true)) {
            throw new \InvalidArgumentException('Nur offene oder genehmigte Abwesenheiten koennen durch eine Krankmeldung automatisch ersetzt werden.');
        }

        $trimmedReason = trim($reason);
        $trimmedActor = trim($decidedByDisplayName);
        $effectiveActor = $trimmedActor !== '' ? $trimmedActor : 'System (Krankmeldung)';
        $previousStatus = $this->status;
        $this->status = AbsenceRequestStatus::Cancelled;
        if ($this->employeeConfirmationStatus->requiresAction()) {
            $this->employeeConfirmationStatus = AbsenceEmployeeConfirmationStatus::NotRequired;
        }

        if ($previousStatus === AbsenceRequestStatus::Pending) {
            $this->decidedAt = $cancelledAt;
            $this->decidedByDisplayName = $effectiveActor;
            $this->decisionReason = $trimmedReason !== '' ? $trimmedReason : null;
        } else {
            $this->cancellationDecidedAt = $cancelledAt;
            $this->cancellationDecidedByDisplayName = $effectiveActor;
            $this->cancellationDecisionReason = $trimmedReason !== '' ? $trimmedReason : null;
        }
    }

    public function cancelDueToTransfer(
        \DateTimeImmutable $cancelledAt,
        string $reason,
        UserId $decidedByUserId,
        string $decidedByDisplayName,
    ): void {
        if (!in_array($this->status, [
            AbsenceRequestStatus::Pending,
            AbsenceRequestStatus::Approved,
            AbsenceRequestStatus::CancellationRequested,
        ], true)) {
            throw new \InvalidArgumentException('Nur offene oder genehmigte Abwesenheiten koennen wegen Versetzung storniert werden.');
        }

        $trimmedReason = trim($reason);
        $trimmedActor = trim($decidedByDisplayName);
        $effectiveActor = $trimmedActor !== '' ? $trimmedActor : 'System (Versetzung)';
        $previousStatus = $this->status;
        $this->status = AbsenceRequestStatus::Cancelled;
        if ($this->employeeConfirmationStatus->requiresAction()) {
            $this->employeeConfirmationStatus = AbsenceEmployeeConfirmationStatus::NotRequired;
        }

        if ($previousStatus === AbsenceRequestStatus::Pending) {
            $this->decidedByUserId = $decidedByUserId->toString();
            $this->decidedAt = $cancelledAt;
            $this->decidedByDisplayName = $effectiveActor;
            $this->decisionReason = $trimmedReason !== '' ? $trimmedReason : null;
        } else {
            $this->cancellationDecidedByUserId = $decidedByUserId->toString();
            $this->cancellationDecidedAt = $cancelledAt;
            $this->cancellationDecidedByDisplayName = $effectiveActor;
            $this->cancellationDecisionReason = $trimmedReason !== '' ? $trimmedReason : null;
        }
    }

    public function requestCancellation(\DateTimeImmutable $requestedAt, ?string $reason = null): void
    {
        if ($this->status === AbsenceRequestStatus::CancellationRequested) {
            throw new \InvalidArgumentException('Fuer diese genehmigte Abwesenheit liegt bereits ein offener Ruecknahme-Antrag vor.');
        }

        if ($this->status !== AbsenceRequestStatus::Approved) {
            throw new \InvalidArgumentException('Nur genehmigte Abwesenheiten koennen zur Ruecknahme angefragt werden.');
        }

        $this->status = AbsenceRequestStatus::CancellationRequested;
        $this->cancellationRequestedAt = $requestedAt;
        $trimmedReason = $reason !== null ? trim($reason) : '';
        $this->cancellationReason = $trimmedReason !== '' ? $trimmedReason : null;
        $this->cancellationDecidedByUserId = null;
        $this->cancellationDecidedByDisplayName = null;
        $this->cancellationDecisionReason = null;
        $this->cancellationDecidedAt = null;
    }

    public function approveCancellation(
        UserId $decidedByUserId,
        string $decidedByDisplayName,
        \DateTimeImmutable $decidedAt,
        ?string $decisionReason = null,
    ): void {
        if ($this->status !== AbsenceRequestStatus::CancellationRequested) {
            throw new \InvalidArgumentException('Es liegt kein offener Ruecknahme-Antrag fuer diese Abwesenheit vor.');
        }

        $this->status = AbsenceRequestStatus::Cancelled;
        if ($this->employeeConfirmationStatus->requiresAction()) {
            $this->employeeConfirmationStatus = AbsenceEmployeeConfirmationStatus::NotRequired;
        }
        $this->cancellationDecidedByUserId = $decidedByUserId->toString();
        $this->cancellationDecidedByDisplayName = trim($decidedByDisplayName);
        $trimmedReason = $decisionReason !== null ? trim($decisionReason) : '';
        $this->cancellationDecisionReason = $trimmedReason !== '' ? $trimmedReason : null;
        $this->cancellationDecidedAt = $decidedAt;
    }

    public function rejectCancellation(
        UserId $decidedByUserId,
        string $decidedByDisplayName,
        \DateTimeImmutable $decidedAt,
        ?string $decisionReason = null,
    ): void {
        if ($this->status !== AbsenceRequestStatus::CancellationRequested) {
            throw new \InvalidArgumentException('Es liegt kein offener Ruecknahme-Antrag fuer diese Abwesenheit vor.');
        }

        $this->status = AbsenceRequestStatus::Approved;
        $this->cancellationDecidedByUserId = $decidedByUserId->toString();
        $this->cancellationDecidedByDisplayName = trim($decidedByDisplayName);
        $trimmedReason = $decisionReason !== null ? trim($decisionReason) : '';
        $this->cancellationDecisionReason = $trimmedReason !== '' ? $trimmedReason : null;
        $this->cancellationDecidedAt = $decidedAt;
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getFacilityId(): FacilityId
    {
        return FacilityId::fromString($this->facilityId);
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

    public function getType(): AbsenceRequestType
    {
        return $this->type;
    }

    public function getCustomCode(): ?string
    {
        return $this->customCode;
    }

    public function getCustomCodeLabel(): ?string
    {
        return $this->customCodeLabel;
    }

    public function getEffectiveLabel(): string
    {
        if ($this->type === AbsenceRequestType::CustomCode) {
            if ($this->customCodeLabel !== null && $this->customCode !== null) {
                return mb_strtolower($this->customCodeLabel, 'UTF-8') === mb_strtolower($this->customCode, 'UTF-8')
                    ? $this->customCodeLabel
                    : sprintf('%s (%s)', $this->customCodeLabel, $this->customCode);
            }

            return $this->customCodeLabel ?? $this->customCode ?? $this->type->label();
        }

        return $this->type->label();
    }

    public function getEffectiveCanonicalDayNote(): string
    {
        if ($this->type === AbsenceRequestType::CustomCode && $this->customCode !== null) {
            return $this->customCode;
        }

        return $this->type->canonicalDayNote();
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

    public function getStartHour(): ?int
    {
        return $this->startHour;
    }

    public function getStartMinute(): ?int
    {
        return $this->startMinute;
    }

    public function getEndHour(): ?int
    {
        return $this->endHour;
    }

    public function getEndMinute(): ?int
    {
        return $this->endMinute;
    }

    public function toTimeRange(): ?TimeRange
    {
        if ($this->startHour === null || $this->startMinute === null || $this->endHour === null || $this->endMinute === null) {
            return null;
        }

        return new TimeRange(
            start: new TimeOfDay($this->startHour, $this->startMinute),
            end: new TimeOfDay($this->endHour, $this->endMinute),
        );
    }

    public function getHourlyWindowFormatted(): ?string
    {
        $range = $this->toTimeRange();
        if ($range === null) {
            return null;
        }

        return sprintf('%s-%s', $range->start->format(), $range->end->format());
    }

    public function getEmployeeNote(): ?string
    {
        return $this->employeeNote;
    }

    public function getStatus(): AbsenceRequestStatus
    {
        return $this->status;
    }

    public function isQuotaExceededAtSubmission(): bool
    {
        return $this->quotaExceededAtSubmission;
    }

    public function getQuotaWarningSummary(): ?string
    {
        return $this->quotaWarningSummary;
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

    public function getCancellationRequestedAt(): ?\DateTimeImmutable
    {
        return $this->cancellationRequestedAt;
    }

    public function getCancellationReason(): ?string
    {
        return $this->cancellationReason;
    }

    public function getCancellationDecidedByDisplayName(): ?string
    {
        return $this->cancellationDecidedByDisplayName;
    }

    public function getCancellationDecisionReason(): ?string
    {
        return $this->cancellationDecisionReason;
    }

    public function getCancellationDecidedAt(): ?\DateTimeImmutable
    {
        return $this->cancellationDecidedAt;
    }

    public function isRecordedByManagement(): bool
    {
        return $this->recordedByManagement;
    }

    public function getEmployeeConfirmationStatus(): AbsenceEmployeeConfirmationStatus
    {
        return $this->employeeConfirmationStatus;
    }

    public function getEmployeeConfirmedAt(): ?\DateTimeImmutable
    {
        return $this->employeeConfirmedAt;
    }

    public function getEmployeeConfirmationNote(): ?string
    {
        return $this->employeeConfirmationNote;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
