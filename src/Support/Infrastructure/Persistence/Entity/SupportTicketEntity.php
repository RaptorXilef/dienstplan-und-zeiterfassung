<?php

declare(strict_types=1);

namespace App\Support\Infrastructure\Persistence\Entity;

use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\UserId;
use App\Support\Domain\SupportContextRouteSanitizer;
use App\Support\Domain\SupportTicketCategory;
use App\Support\Domain\SupportTicketStatus;
use App\Support\Domain\SupportTicketUrgency;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'support_tickets')]
#[ORM\UniqueConstraint(name: 'uniq_support_tickets_number', columns: ['ticket_number'])]
#[ORM\Index(name: 'idx_support_tickets_status_urgency_created', columns: ['status', 'urgency_rank', 'created_at'])]
#[ORM\Index(name: 'idx_support_tickets_assigned_status_urgency', columns: ['assigned_admin_user_id', 'status', 'urgency_rank'])]
#[ORM\Index(name: 'idx_support_tickets_reporter_created', columns: ['reporter_user_id', 'created_at'])]
class SupportTicketEntity
{
    #[ORM\Id]
    #[ORM\Column(type: Types::STRING, length: 36)]
    private string $id;

    #[ORM\Column(name: 'ticket_number', type: Types::STRING, length: 32)]
    private string $ticketNumber;

    #[ORM\Column(name: 'category', type: Types::STRING, length: 24, enumType: SupportTicketCategory::class)]
    private SupportTicketCategory $category;

    #[ORM\Column(name: 'urgency', type: Types::STRING, length: 24, enumType: SupportTicketUrgency::class)]
    private SupportTicketUrgency $urgency;

    #[ORM\Column(name: 'urgency_rank', type: Types::INTEGER)]
    private int $urgencyRank;

    #[ORM\Column(name: 'status', type: Types::STRING, length: 24, enumType: SupportTicketStatus::class)]
    private SupportTicketStatus $status;

    #[ORM\Column(name: 'subject', type: Types::STRING, length: 180)]
    private string $subject;

    #[ORM\Column(name: 'description', type: Types::TEXT)]
    private string $description;

    #[ORM\Column(name: 'reporter_user_id', type: Types::STRING, length: 36, nullable: true)]
    private ?string $reporterUserId;

    #[ORM\Column(name: 'reporter_name_snapshot', type: Types::STRING, length: 160, nullable: true)]
    private ?string $reporterNameSnapshot;

    #[ORM\Column(name: 'reporter_role_snapshot', type: Types::STRING, length: 64)]
    private string $reporterRoleSnapshot;

    #[ORM\Column(name: 'context_carrier_id', type: Types::STRING, length: 36, nullable: true)]
    private ?string $contextCarrierId;

    #[ORM\Column(name: 'context_facility_id', type: Types::STRING, length: 36, nullable: true)]
    private ?string $contextFacilityId;

    #[ORM\Column(name: 'context_facility_name', type: Types::STRING, length: 160, nullable: true)]
    private ?string $contextFacilityName;

    #[ORM\Column(name: 'context_route', type: Types::STRING, length: 255, nullable: true)]
    private ?string $contextRoute;

    #[ORM\Column(name: 'assigned_admin_user_id', type: Types::STRING, length: 36, nullable: true)]
    private ?string $assignedAdminUserId = null;

    #[ORM\Column(name: 'in_progress_by_user_id', type: Types::STRING, length: 36, nullable: true)]
    private ?string $inProgressByUserId = null;

    #[ORM\Column(name: 'internal_note', type: Types::TEXT, nullable: true)]
    private ?string $internalNote = null;

    #[ORM\Column(name: 'reporter_reply', type: Types::TEXT, nullable: true)]
    private ?string $reporterReply = null;

    #[ORM\Column(name: 'resolved_by_user_id', type: Types::STRING, length: 36, nullable: true)]
    private ?string $resolvedByUserId = null;

    #[ORM\Column(name: 'resolved_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $resolvedAt = null;

    #[ORM\Column(name: 'resolved_by_reporter', type: Types::BOOLEAN, options: ['default' => false])]
    private bool $resolvedByReporter = false;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    public function __construct(
        string $id,
        string $ticketNumber,
        SupportTicketCategory $category,
        SupportTicketUrgency $urgency,
        string $subject,
        string $description,
        UserId $reporterUserId,
        string $reporterNameSnapshot,
        string $reporterRoleSnapshot,
        ?CarrierId $contextCarrierId,
        ?FacilityId $contextFacilityId,
        ?string $contextFacilityName,
        ?string $contextRoute,
        \DateTimeImmutable $createdAt,
    ) {
        $trimmedSubject = trim($subject);
        if ($trimmedSubject === '') {
            throw new \InvalidArgumentException('Betreff darf nicht leer sein.');
        }

        $trimmedDescription = trim($description);
        if ($trimmedDescription === '') {
            throw new \InvalidArgumentException('Beschreibung darf nicht leer sein.');
        }

        $nowUtc = $createdAt->setTimezone(new \DateTimeZone('UTC'));

        $this->id = $id;
        $this->ticketNumber = mb_substr(trim($ticketNumber), 0, 32);
        $this->category = $category;
        $this->urgency = $urgency;
        $this->urgencyRank = $urgency->rank();
        $this->status = SupportTicketStatus::Open;
        $this->subject = mb_substr($trimmedSubject, 0, 180);
        $this->description = $trimmedDescription;
        $this->reporterUserId = $reporterUserId->toString();
        $trimmedReporterName = trim($reporterNameSnapshot);
        $this->reporterNameSnapshot = $trimmedReporterName === '' ? null : mb_substr($trimmedReporterName, 0, 160);
        $this->reporterRoleSnapshot = mb_substr(trim($reporterRoleSnapshot), 0, 64);
        $this->contextCarrierId = $contextCarrierId?->toString();
        $this->contextFacilityId = $contextFacilityId?->toString();
        $trimmedFacilityName = $contextFacilityName !== null ? trim($contextFacilityName) : null;
        $this->contextFacilityName = ($trimmedFacilityName === null || $trimmedFacilityName === '')
            ? null
            : mb_substr($trimmedFacilityName, 0, 160);
        $this->contextRoute = SupportContextRouteSanitizer::sanitize($contextRoute);
        $this->createdAt = $nowUtc;
        $this->updatedAt = $nowUtc;
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getTicketNumber(): string
    {
        return $this->ticketNumber;
    }

    public function getCategory(): SupportTicketCategory
    {
        return $this->category;
    }

    public function getUrgency(): SupportTicketUrgency
    {
        return $this->urgency;
    }

    public function getUrgencyRank(): int
    {
        return $this->urgencyRank;
    }

    public function getStatus(): SupportTicketStatus
    {
        return $this->status;
    }

    public function getSubject(): string
    {
        return $this->subject;
    }

    public function getDescription(): string
    {
        return $this->description;
    }

    public function getReporterUserId(): ?UserId
    {
        return $this->reporterUserId !== null ? UserId::fromString($this->reporterUserId) : null;
    }

    public function getReporterUserIdString(): ?string
    {
        return $this->reporterUserId;
    }

    public function getReporterNameSnapshot(): ?string
    {
        return $this->reporterNameSnapshot;
    }

    public function getReporterRoleSnapshot(): string
    {
        return $this->reporterRoleSnapshot;
    }

    public function getContextCarrierId(): ?CarrierId
    {
        return $this->contextCarrierId !== null ? CarrierId::fromString($this->contextCarrierId) : null;
    }

    public function getContextFacilityId(): ?FacilityId
    {
        return $this->contextFacilityId !== null ? FacilityId::fromString($this->contextFacilityId) : null;
    }

    public function getContextFacilityName(): ?string
    {
        return $this->contextFacilityName;
    }

    public function getContextRoute(): ?string
    {
        return $this->contextRoute;
    }

    public function getAssignedAdminUserId(): ?UserId
    {
        return $this->assignedAdminUserId !== null ? UserId::fromString($this->assignedAdminUserId) : null;
    }

    public function getAssignedAdminUserIdString(): ?string
    {
        return $this->assignedAdminUserId;
    }

    public function getInProgressByUserId(): ?UserId
    {
        return $this->inProgressByUserId !== null ? UserId::fromString($this->inProgressByUserId) : null;
    }

    public function getInProgressByUserIdString(): ?string
    {
        return $this->inProgressByUserId;
    }

    public function getInternalNote(): ?string
    {
        return $this->internalNote;
    }

    public function getReporterReply(): ?string
    {
        return $this->reporterReply;
    }

    public function getResolvedByUserId(): ?UserId
    {
        return $this->resolvedByUserId !== null ? UserId::fromString($this->resolvedByUserId) : null;
    }

    public function getResolvedByUserIdString(): ?string
    {
        return $this->resolvedByUserId;
    }

    public function getResolvedAt(): ?\DateTimeImmutable
    {
        return $this->resolvedAt;
    }

    public function isResolvedByReporter(): bool
    {
        return $this->resolvedByReporter;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function updateUrgency(SupportTicketUrgency $urgency, \DateTimeImmutable $now): void
    {
        $this->urgency = $urgency;
        $this->urgencyRank = $urgency->rank();
        $this->updatedAt = $now->setTimezone(new \DateTimeZone('UTC'));
    }

    public function assignAdmin(?UserId $adminUserId, \DateTimeImmutable $now): void
    {
        $this->assignedAdminUserId = $adminUserId?->toString();
        $this->updatedAt = $now->setTimezone(new \DateTimeZone('UTC'));
    }

    public function changeStatus(SupportTicketStatus $newStatus, UserId $actingAdminUserId, \DateTimeImmutable $now): void
    {
        $nowUtc = $now->setTimezone(new \DateTimeZone('UTC'));
        $previousStatus = $this->status;
        $this->status = $newStatus;
        $this->updatedAt = $nowUtc;

        if ($newStatus === SupportTicketStatus::Open) {
            $this->inProgressByUserId = null;
            $this->resolvedByUserId = null;
            $this->resolvedAt = null;
            $this->resolvedByReporter = false;

            return;
        }

        if ($newStatus === SupportTicketStatus::InProgress) {
            if ($previousStatus !== SupportTicketStatus::InProgress || $this->inProgressByUserId === null) {
                $this->inProgressByUserId = $actingAdminUserId->toString();
            }
            $this->assignedAdminUserId ??= $actingAdminUserId->toString();
            $this->resolvedByUserId = null;
            $this->resolvedAt = null;
            $this->resolvedByReporter = false;

            return;
        }

        if ($previousStatus !== SupportTicketStatus::Resolved || $this->resolvedAt === null) {
            $this->resolvedByUserId = $actingAdminUserId->toString();
            $this->resolvedAt = $nowUtc;
            $this->resolvedByReporter = false;
        }
    }

    public function markResolvedByReporter(UserId $reporterUserId, \DateTimeImmutable $now): void
    {
        $nowUtc = $now->setTimezone(new \DateTimeZone('UTC'));
        $this->status = SupportTicketStatus::Resolved;
        $this->resolvedByUserId = $reporterUserId->toString();
        $this->resolvedAt = $nowUtc;
        $this->resolvedByReporter = true;
        $this->updatedAt = $nowUtc;
    }

    public function touch(\DateTimeImmutable $now): void
    {
        $this->updatedAt = $now->setTimezone(new \DateTimeZone('UTC'));
    }

    public function updateNotes(?string $internalNote, ?string $reporterReply, \DateTimeImmutable $now): void
    {
        $trimmedInternal = $internalNote !== null ? trim($internalNote) : null;
        $trimmedReply = $reporterReply !== null ? trim($reporterReply) : null;

        $this->internalNote = ($trimmedInternal === null || $trimmedInternal === '') ? null : $trimmedInternal;
        $this->reporterReply = ($trimmedReply === null || $trimmedReply === '') ? null : $trimmedReply;
        $this->updatedAt = $now->setTimezone(new \DateTimeZone('UTC'));
    }
}
