<?php

declare(strict_types=1);

namespace App\Support\Application;

use App\Contracts\Facility\CarrierDirectoryInterface;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Identity\AdminAccountSummary;
use App\Contracts\Identity\AdminDirectoryLookupInterface;
use App\Contracts\Notifications\MarkReferencedNotificationsReadInterface;
use App\Contracts\Notifications\NotificationDispatcherInterface;
use App\Contracts\Notifications\NotificationDispatchItem;
use App\Contracts\Notifications\NotificationType;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\SecurityAuditRecorderInterface;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\IdGeneratorInterface;
use App\Support\Application\Port\SupportTagRepositoryInterface;
use App\Support\Application\Port\SupportTicketFilter;
use App\Support\Application\Port\SupportTicketRepositoryInterface;
use App\Support\Domain\SupportContextRouteSanitizer;
use App\Support\Domain\SupportTagNormalizer;
use App\Support\Domain\SupportTicketCategory;
use App\Support\Domain\SupportTicketMessageAuthorSide;
use App\Support\Domain\SupportTicketStatus;
use App\Support\Domain\SupportTicketUrgency;
use App\Support\Infrastructure\Persistence\Entity\SupportTagEntity;
use App\Support\Infrastructure\Persistence\Entity\SupportTicketEntity;
use App\Support\Infrastructure\Persistence\Entity\SupportTicketMessageEntity;

final readonly class SupportTicketService
{
    public const string NOTIFICATION_REFERENCE_TYPE = 'support_ticket';
    public const string DELETED_REPORTER_LABEL = 'Geloeschtes Konto';
    public const string FORMER_ADMIN_LABEL = 'ehem. Admin';
    public const int MESSAGE_MAX_LENGTH = 4000;

    public function __construct(
        private SupportTicketRepositoryInterface $ticketRepository,
        private SupportTagRepositoryInterface $tagRepository,
        private AdminDirectoryLookupInterface $adminDirectoryLookup,
        private FacilityDirectoryInterface $facilityDirectory,
        private CarrierDirectoryInterface $carrierDirectory,
        private NotificationDispatcherInterface $notificationDispatcher,
        private MarkReferencedNotificationsReadInterface $markReferencedNotificationsRead,
        private SecurityAuditRecorderInterface $auditRecorder,
        private IdGeneratorInterface $idGenerator,
        private ClockInterface $clock,
    ) {
    }

    public function submitTicket(
        AuthenticatedActorInterface $actor,
        string $rawCategory,
        string $rawUrgency,
        string $rawSubject,
        string $rawDescription,
        ?string $rawContextRoute,
    ): SupportTicketEntity {
        $category = SupportTicketCategory::tryFrom(trim($rawCategory));
        if ($category === null) {
            throw new SupportTicketValidationException('Bitte waehlen Sie eine gueltige Kategorie aus.');
        }

        $urgency = SupportTicketUrgency::tryFrom(trim($rawUrgency));
        if ($urgency === null) {
            throw new SupportTicketValidationException('Bitte waehlen Sie eine gueltige Dringlichkeit aus.');
        }

        $subject = trim($rawSubject);
        if ($subject === '' || mb_strlen($subject) > 180) {
            throw new SupportTicketValidationException('Bitte geben Sie einen Betreff (1 bis 180 Zeichen) ein.');
        }

        $description = trim($rawDescription);
        if ($description === '' || mb_strlen($description) > 10000) {
            throw new SupportTicketValidationException('Bitte beschreiben Sie Ihr Anliegen ausfuehrlich (1 bis 10.000 Zeichen).');
        }

        $now = $this->clock->now();
        $facilityId = $actor->getFacilityId();
        $carrierId = $actor->carrierId();
        $facilityName = null;

        if ($facilityId !== null) {
            $facilitySummary = $this->facilityDirectory->findSummaryById($facilityId);
            if ($facilitySummary !== null) {
                $facilityName = $facilitySummary->name;
                $carrierId ??= $facilitySummary->carrierId;
            }
        }

        if ($facilityName === null && $carrierId !== null) {
            $carrierSummary = $this->carrierDirectory->findById($carrierId);
            if ($carrierSummary !== null) {
                $facilityName = $carrierSummary->name;
            }
        }

        $sanitizedRoute = SupportContextRouteSanitizer::sanitize($rawContextRoute);
        $ticketId = $this->idGenerator->generateUuidV7();
        $ticketNumber = $this->generateNextTicketNumber($now);

        $ticket = new SupportTicketEntity(
            id: $ticketId,
            ticketNumber: $ticketNumber,
            category: $category,
            urgency: $urgency,
            subject: $subject,
            description: $description,
            reporterUserId: $actor->getActorUserId(),
            reporterNameSnapshot: $actor->getDisplayName(),
            reporterRoleSnapshot: $actor->highestRole()->label(),
            contextCarrierId: $carrierId,
            contextFacilityId: $facilityId,
            contextFacilityName: $facilityName,
            contextRoute: $sanitizedRoute,
            createdAt: $now,
        );

        $this->ticketRepository->save($ticket);

        $this->auditRecorder->recordAuditEvent(
            actor: $actor,
            action: 'support.ticket_created',
            targetType: 'support_ticket',
            targetId: $ticket->getId(),
            metadata: [
                'ticket_number' => $ticket->getTicketNumber(),
                'category' => $ticket->getCategory()->value,
                'urgency' => $ticket->getUrgency()->value,
                'context_route' => $ticket->getContextRoute(),
            ],
        );

        $this->notifyAdminsOfNewTicket($ticket, $actor);

        return $ticket;
    }

    /**
     * @param list<string> $selectedTagIds
     */
    public function updateTicketByAdmin(
        AuthenticatedActorInterface $adminActor,
        string $ticketId,
        string $rawStatus,
        string $rawUrgency,
        ?string $rawAssignedAdminUserId,
        array $selectedTagIds,
        string $rawNewTags,
        ?string $internalNote,
        ?string $reporterReply,
    ): SupportTicketEntity {
        $ticket = $this->ticketRepository->findById($ticketId);
        if ($ticket === null) {
            throw new SupportTicketNotFoundException('Support-Ticket wurde nicht gefunden.');
        }

        $newStatus = SupportTicketStatus::tryFrom(trim($rawStatus));
        if ($newStatus === null) {
            throw new SupportTicketValidationException('Ungueltiger Ticket-Status.');
        }

        $newUrgency = SupportTicketUrgency::tryFrom(trim($rawUrgency));
        if ($newUrgency === null) {
            throw new SupportTicketValidationException('Ungueltige Dringlichkeit.');
        }

        $activeAdmins = $this->adminDirectoryLookup->findActiveAdmins();
        $activeAdminMap = [];
        foreach ($activeAdmins as $adminSummary) {
            $activeAdminMap[$adminSummary->userId->toString()] = $adminSummary;
        }

        $trimmedAssignee = $rawAssignedAdminUserId !== null ? trim($rawAssignedAdminUserId) : '';
        $newAssigneeId = null;
        if ($trimmedAssignee !== '') {
            if (!isset($activeAdminMap[$trimmedAssignee])) {
                throw new SupportTicketValidationException('Die ausgewaehlte Person ist kein aktives Admin- oder Superadmin-Konto.');
            }

            $newAssigneeId = $activeAdminMap[$trimmedAssignee]->userId;
        }

        $now = $this->clock->now();
        $previousStatus = $ticket->getStatus();
        $previousAssigneeIdString = $ticket->getAssignedAdminUserIdString();

        $ticket->updateUrgency($newUrgency, $now);
        $ticket->assignAdmin($newAssigneeId, $now);
        $ticket->changeStatus($newStatus, $adminActor->getActorUserId(), $now);
        $ticket->updateNotes($internalNote, $reporterReply, $now);

        $this->ticketRepository->save($ticket);

        // Resolve existing + inline newly created tags
        $resolvedTagIds = $this->resolveAndCreateTagIds($selectedTagIds, $rawNewTags, $now);
        $this->ticketRepository->replaceTicketTags($ticket->getId(), $resolvedTagIds);

        $becameResolved = $previousStatus !== SupportTicketStatus::Resolved && $newStatus === SupportTicketStatus::Resolved;
        $effectiveAssigneeIdString = $ticket->getAssignedAdminUserIdString();
        $assigneeChangedToOtherAdmin = $effectiveAssigneeIdString !== null
            && $effectiveAssigneeIdString !== $previousAssigneeIdString
            && $effectiveAssigneeIdString !== $adminActor->getActorUserId()->toString()
            && $newStatus !== SupportTicketStatus::Resolved;

        if ($becameResolved) {
            // Clear unread admin notifications FIRST across ALL admins, before notifying the reporter
            $this->markReferencedNotificationsRead->markUnreadReadByReference(
                self::NOTIFICATION_REFERENCE_TYPE,
                $ticket->getId(),
            );

            $this->notifyReporterOfResolution($ticket, $adminActor);
        } elseif ($assigneeChangedToOtherAdmin && isset($activeAdminMap[$effectiveAssigneeIdString])) {
            $this->notifyAdminOfAssignment($ticket, $activeAdminMap[$effectiveAssigneeIdString], $adminActor);
        }

        $this->auditRecorder->recordAuditEvent(
            actor: $adminActor,
            action: $becameResolved ? 'support.ticket_resolved' : 'support.ticket_updated',
            targetType: 'support_ticket',
            targetId: $ticket->getId(),
            metadata: [
                'ticket_number' => $ticket->getTicketNumber(),
                'status' => $ticket->getStatus()->value,
                'urgency' => $ticket->getUrgency()->value,
                'assigned_admin_user_id' => $ticket->getAssignedAdminUserIdString(),
                'tag_count' => count($resolvedTagIds),
            ],
        );

        return $ticket;
    }

    public function renameTag(AuthenticatedActorInterface $adminActor, string $tagId, string $rawName): SupportTagEntity
    {
        $tag = $this->tagRepository->findById($tagId);
        if ($tag === null) {
            throw new SupportTicketNotFoundException('Tag wurde nicht gefunden.');
        }

        $normalizedName = SupportTagNormalizer::normalizeName($rawName);
        $normalizedSlug = $normalizedName !== null ? SupportTagNormalizer::slugify($normalizedName) : null;
        if ($normalizedName === null || $normalizedSlug === null) {
            throw new SupportTicketValidationException('Bitte geben Sie einen gueltigen Tag-Namen ein.');
        }

        $existing = $this->tagRepository->findBySlug($normalizedSlug);
        if ($existing !== null && $existing->getId() !== $tag->getId()) {
            throw new SupportTicketValidationException(sprintf('Ein Tag mit der Kennung "%s" existiert bereits.', $existing->getName()));
        }

        $tag->rename($normalizedName, $normalizedSlug);
        $this->tagRepository->save($tag);

        return $tag;
    }

    public function deleteTag(AuthenticatedActorInterface $adminActor, string $tagId): void
    {
        $tag = $this->tagRepository->findById($tagId);
        if ($tag === null) {
            throw new SupportTicketNotFoundException('Tag wurde nicht gefunden.');
        }

        $tagName = $tag->getName();
        $this->ticketRepository->deleteTagLinksForTag($tag->getId());
        $this->tagRepository->delete($tag);

        $this->auditRecorder->recordAuditEvent(
            actor: $adminActor,
            action: 'support.tag_deleted',
            targetType: 'support_tag',
            targetId: $tagId,
            metadata: [
                'tag_name' => $tagName,
            ],
        );
    }

    public function postReporterMessage(
        AuthenticatedActorInterface $actor,
        string $ticketId,
        string $rawBody,
    ): SupportTicketMessageEntity {
        $ticket = $this->ticketRepository->findById($ticketId);
        if ($ticket === null) {
            throw new SupportTicketNotFoundException('Support-Ticket wurde nicht gefunden.');
        }

        if ($ticket->getReporterUserId() === null || !$ticket->getReporterUserId()->equals($actor->getActorUserId())) {
            throw new SupportTicketAccessDeniedException('Sie duerfen nur auf Ihre eigenen Support-Meldungen antworten.');
        }

        if ($ticket->getStatus() === SupportTicketStatus::Resolved) {
            throw new SupportTicketValidationException('Zu erledigten Meldungen koennen keine weiteren Nachrichten gesendet werden.');
        }

        $body = trim($rawBody);
        if ($body === '' || mb_strlen($body) > self::MESSAGE_MAX_LENGTH) {
            throw new SupportTicketValidationException('Bitte geben Sie eine Nachricht (1 bis 4.000 Zeichen) ein.');
        }

        $now = $this->clock->now();
        $message = new SupportTicketMessageEntity(
            id: $this->idGenerator->generateUuidV7(),
            ticketId: $ticket->getId(),
            authorUserId: $actor->getActorUserId(),
            authorNameSnapshot: $actor->getDisplayName(),
            authorSide: SupportTicketMessageAuthorSide::Reporter,
            body: $body,
            createdAt: $now,
        );

        $ticket->touch($now);
        $this->ticketRepository->saveMessage($message);
        $this->ticketRepository->save($ticket);

        $this->auditRecorder->recordAuditEvent(
            actor: $actor,
            action: 'support.ticket_message_posted',
            targetType: 'support_ticket',
            targetId: $ticket->getId(),
            metadata: [
                'ticket_number' => $ticket->getTicketNumber(),
                'author_side' => SupportTicketMessageAuthorSide::Reporter->value,
                'message_id' => $message->getId(),
            ],
        );

        $this->notifyAdminsOfReporterMessage($ticket, $actor, $body);

        return $message;
    }

    public function postAdminMessage(
        AuthenticatedActorInterface $adminActor,
        string $ticketId,
        string $rawBody,
    ): SupportTicketMessageEntity {
        $ticket = $this->ticketRepository->findById($ticketId);
        if ($ticket === null) {
            throw new SupportTicketNotFoundException('Support-Ticket wurde nicht gefunden.');
        }

        if ($ticket->getStatus() === SupportTicketStatus::Resolved) {
            throw new SupportTicketValidationException('Zu erledigten Meldungen koennen keine weiteren Nachrichten gesendet werden.');
        }

        $body = trim($rawBody);
        if ($body === '' || mb_strlen($body) > self::MESSAGE_MAX_LENGTH) {
            throw new SupportTicketValidationException('Bitte geben Sie eine Nachricht (1 bis 4.000 Zeichen) ein.');
        }

        $now = $this->clock->now();
        $message = new SupportTicketMessageEntity(
            id: $this->idGenerator->generateUuidV7(),
            ticketId: $ticket->getId(),
            authorUserId: $adminActor->getActorUserId(),
            authorNameSnapshot: $adminActor->getDisplayName(),
            authorSide: SupportTicketMessageAuthorSide::Admin,
            body: $body,
            createdAt: $now,
        );

        $ticket->touch($now);
        $this->ticketRepository->saveMessage($message);
        $this->ticketRepository->save($ticket);

        $this->auditRecorder->recordAuditEvent(
            actor: $adminActor,
            action: 'support.ticket_message_posted',
            targetType: 'support_ticket',
            targetId: $ticket->getId(),
            metadata: [
                'ticket_number' => $ticket->getTicketNumber(),
                'author_side' => SupportTicketMessageAuthorSide::Admin->value,
                'message_id' => $message->getId(),
            ],
        );

        $this->notifyReporterOfAdminMessage($ticket, $adminActor, $body);

        return $message;
    }

    /**
     * @return array{ticket: SupportTicketEntity, alreadyResolved: bool}
     */
    public function resolveByReporter(
        AuthenticatedActorInterface $actor,
        string $ticketId,
        ?string $rawClosingNote = null,
    ): array {
        $ticket = $this->ticketRepository->findById($ticketId);
        if ($ticket === null) {
            throw new SupportTicketNotFoundException('Support-Ticket wurde nicht gefunden.');
        }

        if ($ticket->getReporterUserId() === null || !$ticket->getReporterUserId()->equals($actor->getActorUserId())) {
            throw new SupportTicketAccessDeniedException('Sie duerfen nur Ihre eigenen Support-Meldungen als erledigt markieren.');
        }

        if ($ticket->getStatus() === SupportTicketStatus::Resolved) {
            return [
                'ticket' => $ticket,
                'alreadyResolved' => true,
            ];
        }

        $closingNote = $rawClosingNote !== null ? trim($rawClosingNote) : '';
        if ($closingNote !== '' && mb_strlen($closingNote) > self::MESSAGE_MAX_LENGTH) {
            throw new SupportTicketValidationException('Die Abschlussnotiz darf maximal 4.000 Zeichen enthalten.');
        }

        $now = $this->clock->now();
        if ($closingNote !== '') {
            $closingMessage = new SupportTicketMessageEntity(
                id: $this->idGenerator->generateUuidV7(),
                ticketId: $ticket->getId(),
                authorUserId: $actor->getActorUserId(),
                authorNameSnapshot: $actor->getDisplayName(),
                authorSide: SupportTicketMessageAuthorSide::Reporter,
                body: $closingNote,
                createdAt: $now,
            );
            $this->ticketRepository->saveMessage($closingMessage);
        }

        $ticket->markResolvedByReporter($actor->getActorUserId(), $now);
        $this->ticketRepository->save($ticket);

        // Immediately clear ALL unread Admin In-App notifications for this ticket across all admins
        $this->markReferencedNotificationsRead->markUnreadReadByReference(
            self::NOTIFICATION_REFERENCE_TYPE,
            $ticket->getId(),
        );

        $this->auditRecorder->recordAuditEvent(
            actor: $actor,
            action: 'support.ticket_self_resolved',
            targetType: 'support_ticket',
            targetId: $ticket->getId(),
            metadata: [
                'ticket_number' => $ticket->getTicketNumber(),
                'has_closing_note' => $closingNote !== '',
            ],
        );

        return [
            'ticket' => $ticket,
            'alreadyResolved' => false,
        ];
    }

    /**
     * @return list<SupportTicketEntity>
     */
    public function listForReporter(AuthenticatedActorInterface $actor, string $filter = 'all'): array
    {
        return $this->ticketRepository->findForReporter($actor->getActorUserId(), $filter);
    }

    /**
     * @return array{
     *     tickets: list<SupportTicketEntity>,
     *     counts: array{active: int, resolved: int, all: int},
     *     messagesByTicketId: array<string, list<SupportTicketMessageEntity>>,
     *     messageSummariesByTicketId: array<string, array{count: int, lastAuthorSide: ?SupportTicketMessageAuthorSide}>,
     * }
     */
    public function buildReporterOverviewData(AuthenticatedActorInterface $actor, string $filter = 'active'): array
    {
        $normalizedFilter = in_array($filter, ['active', 'resolved', 'all'], true) ? $filter : 'active';
        $tickets = $this->ticketRepository->findForReporter($actor->getActorUserId(), $normalizedFilter);
        $counts = $this->ticketRepository->countForReporterByFilter($actor->getActorUserId());

        $ticketIds = [];
        foreach ($tickets as $ticket) {
            $ticketIds[] = $ticket->getId();
        }

        $messagesByTicketId = $this->ticketRepository->findMessagesByTicketIds($ticketIds);
        $messageSummariesByTicketId = [];
        foreach ($messagesByTicketId as $ticketId => $messages) {
            $lastMessage = $messages[array_key_last($messages)];
            $messageSummariesByTicketId[$ticketId] = [
                'count' => count($messages),
                'lastAuthorSide' => $lastMessage->getAuthorSide(),
            ];
        }

        return [
            'tickets' => $tickets,
            'counts' => $counts,
            'messagesByTicketId' => $messagesByTicketId,
            'messageSummariesByTicketId' => $messageSummariesByTicketId,
        ];
    }

    /**
     * @return array{
     *     tickets: list<SupportTicketEntity>,
     *     statusCounts: array{open: int, in_progress: int, resolved: int},
     *     tagsByTicketId: array<string, list<SupportTagEntity>>,
     *     allTags: list<SupportTagEntity>,
     *     tagCounts: array<string, int>,
     *     activeAdmins: list<AdminAccountSummary>,
     *     adminNames: array<string, string>,
     *     messageSummariesByTicketId: array<string, array{count: int, lastAuthorSide: ?SupportTicketMessageAuthorSide}>,
     * }
     */
    public function buildAdminIndexData(SupportTicketFilter $filter): array
    {
        $tickets = $this->ticketRepository->findForAdmin($filter);
        $allTags = $this->tagRepository->findAllOrdered();
        $tagCounts = $this->tagRepository->countTicketsPerTag();
        $statusCounts = $this->ticketRepository->countByStatus();
        $activeAdmins = $this->adminDirectoryLookup->findActiveAdmins();

        $tagsById = [];
        foreach ($allTags as $tag) {
            $tagsById[$tag->getId()] = $tag;
        }

        $ticketIds = [];
        $userIdsToResolve = [];
        foreach ($tickets as $ticket) {
            $ticketIds[] = $ticket->getId();
            if ($ticket->getAssignedAdminUserIdString() !== null) {
                $userIdsToResolve[] = $ticket->getAssignedAdminUserIdString();
            }
            if ($ticket->getInProgressByUserIdString() !== null) {
                $userIdsToResolve[] = $ticket->getInProgressByUserIdString();
            }
            if ($ticket->getResolvedByUserIdString() !== null) {
                $userIdsToResolve[] = $ticket->getResolvedByUserIdString();
            }
        }

        $tagIdsByTicket = $this->ticketRepository->findTagIdsByTicketIds($ticketIds);
        $tagsByTicketId = [];
        foreach ($ticketIds as $ticketId) {
            $ticketTags = [];
            foreach ($tagIdsByTicket[$ticketId] ?? [] as $tagId) {
                if (isset($tagsById[$tagId])) {
                    $ticketTags[] = $tagsById[$tagId];
                }
            }
            $tagsByTicketId[$ticketId] = $ticketTags;
        }

        $adminNames = $this->adminDirectoryLookup->findDisplayNamesByIds($userIdsToResolve);
        $messageSummariesByTicketId = $this->ticketRepository->summarizeMessagesByTicketIds($ticketIds);

        return [
            'tickets' => $tickets,
            'statusCounts' => $statusCounts,
            'tagsByTicketId' => $tagsByTicketId,
            'allTags' => $allTags,
            'tagCounts' => $tagCounts,
            'activeAdmins' => $activeAdmins,
            'adminNames' => $adminNames,
            'messageSummariesByTicketId' => $messageSummariesByTicketId,
        ];
    }

    /**
     * @return array{
     *     ticket: SupportTicketEntity,
     *     selectedTagIds: list<string>,
     *     ticketTags: list<SupportTagEntity>,
     *     allTags: list<SupportTagEntity>,
     *     activeAdmins: list<AdminAccountSummary>,
     *     adminNames: array<string, string>,
     *     messages: list<SupportTicketMessageEntity>,
     * }
     */
    public function buildAdminDetailData(string $ticketId): array
    {
        $ticket = $this->ticketRepository->findById($ticketId);
        if ($ticket === null) {
            throw new SupportTicketNotFoundException('Support-Ticket wurde nicht gefunden.');
        }

        $allTags = $this->tagRepository->findAllOrdered();
        $tagsById = [];
        foreach ($allTags as $tag) {
            $tagsById[$tag->getId()] = $tag;
        }

        $tagIdsMap = $this->ticketRepository->findTagIdsByTicketIds([$ticket->getId()]);
        $selectedTagIds = $tagIdsMap[$ticket->getId()] ?? [];
        $ticketTags = [];
        foreach ($selectedTagIds as $tagId) {
            if (isset($tagsById[$tagId])) {
                $ticketTags[] = $tagsById[$tagId];
            }
        }

        $userIdsToResolve = [];
        if ($ticket->getAssignedAdminUserIdString() !== null) {
            $userIdsToResolve[] = $ticket->getAssignedAdminUserIdString();
        }
        if ($ticket->getInProgressByUserIdString() !== null) {
            $userIdsToResolve[] = $ticket->getInProgressByUserIdString();
        }
        if ($ticket->getResolvedByUserIdString() !== null) {
            $userIdsToResolve[] = $ticket->getResolvedByUserIdString();
        }

        $messagesMap = $this->ticketRepository->findMessagesByTicketIds([$ticket->getId()]);

        return [
            'ticket' => $ticket,
            'selectedTagIds' => $selectedTagIds,
            'ticketTags' => $ticketTags,
            'allTags' => $allTags,
            'activeAdmins' => $this->adminDirectoryLookup->findActiveAdmins(),
            'adminNames' => $this->adminDirectoryLookup->findDisplayNamesByIds($userIdsToResolve),
            'messages' => $messagesMap[$ticket->getId()] ?? [],
        ];
    }

    public function resolveContextPreview(AuthenticatedActorInterface $actor): string
    {
        $facilityId = $actor->getFacilityId();
        if ($facilityId !== null) {
            $summary = $this->facilityDirectory->findSummaryById($facilityId);
            if ($summary !== null) {
                return $summary->name;
            }
        }

        $carrierId = $actor->carrierId();
        if ($carrierId !== null) {
            $carrier = $this->carrierDirectory->findById($carrierId);
            if ($carrier !== null) {
                return $carrier->name;
            }
        }

        return 'Global / System';
    }

    private function generateNextTicketNumber(\DateTimeImmutable $now): string
    {
        $year = (int) $now->format('Y');
        $sequence = $this->ticketRepository->findMaxSequenceForYear($year) + 1;

        for ($attempt = 0; $attempt < 50; ++$attempt) {
            $candidate = sprintf('SUP-%04d-%04d', $year, $sequence + $attempt);
            if (!$this->ticketRepository->existsByTicketNumber($candidate)) {
                return $candidate;
            }
        }

        return sprintf('SUP-%04d-%s', $year, strtoupper(substr(bin2hex(random_bytes(4)), 0, 8)));
    }

    /**
     * @param list<string> $selectedTagIds
     *
     * @return list<string>
     */
    private function resolveAndCreateTagIds(array $selectedTagIds, string $rawNewTags, \DateTimeImmutable $now): array
    {
        $resolvedIds = [];

        if ($selectedTagIds !== []) {
            foreach ($this->tagRepository->findByIds($selectedTagIds) as $existingTag) {
                $resolvedIds[$existingTag->getId()] = $existingTag->getId();
            }
        }

        foreach (SupportTagNormalizer::parseCommaSeparatedList($rawNewTags) as $parsedTag) {
            $existing = $this->tagRepository->findBySlug($parsedTag['slug']);
            if ($existing !== null) {
                $resolvedIds[$existing->getId()] = $existing->getId();
                continue;
            }

            $newTag = new SupportTagEntity(
                id: $this->idGenerator->generateUuidV7(),
                name: $parsedTag['name'],
                slug: $parsedTag['slug'],
                createdAt: $now,
            );
            $this->tagRepository->save($newTag);
            $resolvedIds[$newTag->getId()] = $newTag->getId();
        }

        return array_values($resolvedIds);
    }

    private function notifyAdminsOfNewTicket(SupportTicketEntity $ticket, AuthenticatedActorInterface $reporter): void
    {
        $admins = $this->adminDirectoryLookup->findActiveAdmins();
        $items = [];

        $actionUrl = '/admin/support/'.$ticket->getId();
        $title = sprintf(
            'Support %s [%s]: %s',
            $ticket->getTicketNumber(),
            $ticket->getUrgency()->label(),
            $ticket->getSubject(),
        );

        $contextSuffix = $ticket->getContextFacilityName() !== null
            ? sprintf(' (Bereich: %s)', $ticket->getContextFacilityName())
            : '';

        $body = sprintf(
            '%s (%s) hat eine neue Meldung in der Kategorie "%s" mit Dringlichkeit "%s" eingereicht%s.',
            $reporter->getDisplayName(),
            $ticket->getReporterRoleSnapshot(),
            $ticket->getCategory()->label(),
            $ticket->getUrgency()->label(),
            $contextSuffix,
        );

        foreach ($admins as $admin) {
            if ($admin->userId->equals($reporter->getActorUserId())) {
                continue;
            }

            $items[] = new NotificationDispatchItem(
                recipientUserId: $admin->userId,
                facilityId: null,
                type: NotificationType::SupportTicketCreated,
                title: $title,
                body: $body,
                actionUrl: $actionUrl,
                referenceType: self::NOTIFICATION_REFERENCE_TYPE,
                referenceId: $ticket->getId(),
                isSystemLevelMail: true,
            );
        }

        if ($items !== []) {
            $this->notificationDispatcher->dispatch(...$items);
        }
    }

    private function notifyAdminOfAssignment(
        SupportTicketEntity $ticket,
        AdminAccountSummary $assignee,
        AuthenticatedActorInterface $assigningAdmin,
    ): void {
        $actionUrl = '/admin/support/'.$ticket->getId();
        $title = sprintf(
            'Zugewiesen: %s [%s] - %s',
            $ticket->getTicketNumber(),
            $ticket->getUrgency()->label(),
            $ticket->getSubject(),
        );
        $body = sprintf(
            '%s hat Ihnen die Support-Meldung %s ("%s", Dringlichkeit: %s) zugewiesen.',
            $assigningAdmin->getDisplayName(),
            $ticket->getTicketNumber(),
            $ticket->getSubject(),
            $ticket->getUrgency()->label(),
        );

        $this->notificationDispatcher->dispatch(new NotificationDispatchItem(
            recipientUserId: $assignee->userId,
            facilityId: null,
            type: NotificationType::SupportTicketAssigned,
            title: $title,
            body: $body,
            actionUrl: $actionUrl,
            referenceType: self::NOTIFICATION_REFERENCE_TYPE,
            referenceId: $ticket->getId(),
            isSystemLevelMail: true,
        ));
    }

    private function notifyReporterOfResolution(
        SupportTicketEntity $ticket,
        AuthenticatedActorInterface $resolvingAdmin,
    ): void {
        $reporterUserId = $ticket->getReporterUserId();
        if ($reporterUserId === null || $reporterUserId->equals($resolvingAdmin->getActorUserId())) {
            return;
        }

        if (!$this->adminDirectoryLookup->isEffectivelyActiveUser($reporterUserId)) {
            return;
        }

        $replyExcerpt = '';
        if ($ticket->getReporterReply() !== null) {
            $replyExcerpt = sprintf(' Rueckmeldung: %s', mb_substr($ticket->getReporterReply(), 0, 260));
        }

        $this->notificationDispatcher->dispatch(new NotificationDispatchItem(
            recipientUserId: $reporterUserId,
            facilityId: $ticket->getContextFacilityId(),
            type: NotificationType::SupportTicketResolved,
            title: sprintf('Ihre Support-Meldung %s wurde erledigt', $ticket->getTicketNumber()),
            body: sprintf(
                'Ihre Meldung "%s" (%s) wurde als erledigt markiert.%s',
                $ticket->getSubject(),
                $ticket->getTicketNumber(),
                $replyExcerpt,
            ),
            actionUrl: '/support?filter=resolved#ticket-'.$ticket->getId(),
            referenceType: self::NOTIFICATION_REFERENCE_TYPE,
            referenceId: $ticket->getId(),
            isSystemLevelMail: true,
        ));
    }

    private function notifyReporterOfAdminMessage(
        SupportTicketEntity $ticket,
        AuthenticatedActorInterface $adminActor,
        string $messageBody,
    ): void {
        $reporterUserId = $ticket->getReporterUserId();
        if ($reporterUserId === null || $reporterUserId->equals($adminActor->getActorUserId())) {
            return;
        }

        if (!$this->adminDirectoryLookup->isEffectivelyActiveUser($reporterUserId)) {
            return;
        }

        $excerpt = mb_substr($messageBody, 0, 260);
        if (mb_strlen($messageBody) > 260) {
            $excerpt .= '...';
        }

        $this->notificationDispatcher->dispatch(new NotificationDispatchItem(
            recipientUserId: $reporterUserId,
            facilityId: $ticket->getContextFacilityId(),
            type: NotificationType::SupportTicketAdminReplied,
            title: sprintf('Rueckfrage / Antwort zu %s: %s', $ticket->getTicketNumber(), $ticket->getSubject()),
            body: sprintf(
                'Der Support hat zu Ihrer Meldung "%s" (%s) geantwortet: %s',
                $ticket->getSubject(),
                $ticket->getTicketNumber(),
                $excerpt,
            ),
            actionUrl: '/support?filter=active#ticket-'.$ticket->getId(),
            referenceType: self::NOTIFICATION_REFERENCE_TYPE,
            referenceId: $ticket->getId(),
            isSystemLevelMail: true,
        ));
    }

    private function notifyAdminsOfReporterMessage(
        SupportTicketEntity $ticket,
        AuthenticatedActorInterface $reporterActor,
        string $messageBody,
    ): void {
        $activeAdmins = $this->adminDirectoryLookup->findActiveAdmins();
        $activeAdminMap = [];
        foreach ($activeAdmins as $admin) {
            $activeAdminMap[$admin->userId->toString()] = $admin;
        }

        $assignedAdminId = $ticket->getAssignedAdminUserIdString();
        if ($assignedAdminId !== null && isset($activeAdminMap[$assignedAdminId])) {
            $recipients = [$activeAdminMap[$assignedAdminId]];
        } else {
            $recipients = $activeAdmins;
        }

        $excerpt = mb_substr($messageBody, 0, 260);
        if (mb_strlen($messageBody) > 260) {
            $excerpt .= '...';
        }

        $actionUrl = '/admin/support/'.$ticket->getId().'#messages';
        $title = sprintf('Neue Antwort zu %s: %s', $ticket->getTicketNumber(), $ticket->getSubject());
        $body = sprintf(
            '%s hat auf Support-Meldung %s ("%s") geantwortet: %s',
            $reporterActor->getDisplayName(),
            $ticket->getTicketNumber(),
            $ticket->getSubject(),
            $excerpt,
        );

        $items = [];
        foreach ($recipients as $admin) {
            if ($admin->userId->equals($reporterActor->getActorUserId())) {
                continue;
            }

            $items[] = new NotificationDispatchItem(
                recipientUserId: $admin->userId,
                facilityId: null,
                type: NotificationType::SupportTicketReporterReplied,
                title: $title,
                body: $body,
                actionUrl: $actionUrl,
                referenceType: self::NOTIFICATION_REFERENCE_TYPE,
                referenceId: $ticket->getId(),
                isSystemLevelMail: true,
            );
        }

        if ($items !== []) {
            $this->notificationDispatcher->dispatch(...$items);
        }
    }
}
