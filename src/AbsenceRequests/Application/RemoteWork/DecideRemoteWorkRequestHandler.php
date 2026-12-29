<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Application\RemoteWork;

use App\AbsenceRequests\Application\AbsenceRequestsAccessDeniedException;
use App\AbsenceRequests\Application\AbsenceRequestsNotFoundException;
use App\AbsenceRequests\Application\AbsenceRequestsValidationException;
use App\AbsenceRequests\Application\Port\RemoteWorkRequestRepositoryInterface;
use App\AbsenceRequests\Application\Security\AbsenceRequestsAccessPolicy;
use App\AbsenceRequests\Application\Support\WorkspaceAbsenceSupport;
use App\AbsenceRequests\Domain\RemoteWorkRequestStatus;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\RemoteWorkAuthorizationRequestEntity;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Identity\FacilityNotificationRecipientLookupInterface;
use App\Contracts\Notifications\NotificationDispatcherInterface;
use App\Contracts\Notifications\NotificationDispatchItem;
use App\Contracts\Notifications\NotificationType;
use App\Contracts\Security\LeadApprovalPolicyInterface;
use App\Contracts\Security\SecurityAuditRecorderInterface;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ScopedWorkspaceWriterInterface;
use App\SharedKernel\Domain\ClockInterface;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

final readonly class DecideRemoteWorkRequestHandler
{
    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private RemoteWorkRequestRepositoryInterface $remoteWorkRequestRepository,
        private WorkspaceAbsenceSupport $workspaceSupport,
        private PlanningWorkspaceRepositoryInterface $workspaceRepository,
        private ClockInterface $clock,
        private AbsenceRequestsAccessPolicy $accessPolicy = new AbsenceRequestsAccessPolicy(),
        private ?NotificationDispatcherInterface $notificationDispatcher = null,
        private ?FacilityNotificationRecipientLookupInterface $recipientLookup = null,
        private ?LeadApprovalPolicyInterface $leadApprovalPolicy = null,
        private ?SecurityAuditRecorderInterface $auditRecorder = null,
        private ?EntityManagerInterface $entityManager = null,
        private ?ScopedWorkspaceWriterInterface $scopedWorkspaceWriter = null,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function handle(DecideRemoteWorkRequestCommand $command): RemoteWorkAuthorizationRequestEntity
    {
        $facility = $this->facilityDirectory->findSummaryById($command->facilityId);
        if ($facility === null) {
            throw new AbsenceRequestsNotFoundException('Einrichtung wurde nicht gefunden.');
        }

        if (!$this->accessPolicy->canAccessApprovalsQueue($command->actor, $facility)) {
            throw new AbsenceRequestsAccessDeniedException('Keine Berechtigung zum Entscheiden ueber Homeoffice-Freigabeantraege.');
        }

        $now = $this->clock->now();

        $executeDecision = function () use ($command, $facility, $now): array {
            $request = $this->remoteWorkRequestRepository->findByIdForUpdate($command->requestId);
            if ($request === null || !$request->getFacilityId()->equals($command->facilityId)) {
                throw new AbsenceRequestsNotFoundException('Homeoffice-Freigabeantrag wurde nicht gefunden.');
            }

            $requiresLeadApproval = $this->leadApprovalPolicy?->requiresLeadApprovalForStaff($facility->id, $request->getStaffId()) ?? false;
            if (!$this->accessPolicy->canDecideAbsenceRequestForStaff($command->actor, $facility, $request->getStaffId())) {
                throw new AbsenceRequestsAccessDeniedException($requiresLeadApproval ? 'Homeoffice-Antraege der Einrichtungsleitung duerfen bei aktiver Freigabepflicht ausschliesslich durch zugewiesene Freigeber entschieden werden.' : 'Keine Berechtigung zum Entscheiden ueber Homeoffice-Freigabeantraege.');
            }

            try {
                if ($command->decision === DecideRemoteWorkRequestCommand::DECISION_APPROVE) {
                    if ($request->getStatus() !== RemoteWorkRequestStatus::Pending) {
                        throw new AbsenceRequestsValidationException('Nur offene Homeoffice-Antraege koennen genehmigt werden.');
                    }

                    $request->approve(
                        decidedByUserId: $command->actor->getActorUserId(),
                        decidedByDisplayName: $command->actor->getDisplayName(),
                        decidedAt: $now,
                        decisionReason: $command->decisionReason,
                    );

                    $todayYear = (int) $this->clock->today()->format('Y');
                    $snapshots = $this->workspaceSupport->loadSnapshotsForYears(
                        $command->facilityId,
                        array_values(array_unique([$facility->planningYear, $todayYear])),
                    );

                    $scopedWriter = $this->scopedWorkspaceWriter
                        ?? ($this->workspaceRepository instanceof ScopedWorkspaceWriterInterface ? $this->workspaceRepository : null);

                    foreach ($snapshots as $snapshot) {
                        $changed = false;
                        $updatedStaff = [];
                        foreach ($snapshot->staffMembers as $member) {
                            if ($member->id->equals($request->getStaffId())) {
                                if (!$member->remoteWorkAllowed) {
                                    $changed = true;
                                }
                                $updatedStaff[] = $member->withRemoteWorkAllowed(true);
                            } else {
                                $updatedStaff[] = $member;
                            }
                        }

                        if ($changed) {
                            if ($scopedWriter !== null) {
                                $scopedWriter->saveStaffMembers($snapshot->facilityId, $snapshot->planningYear, $updatedStaff);
                            } else {
                                $this->workspaceRepository->save($snapshot->withStaffMembers($updatedStaff));
                            }
                        }
                    }
                } elseif ($command->decision === DecideRemoteWorkRequestCommand::DECISION_REJECT) {
                    if ($request->getStatus() !== RemoteWorkRequestStatus::Pending) {
                        throw new AbsenceRequestsValidationException('Nur offene Homeoffice-Antraege koennen abgelehnt werden.');
                    }

                    $request->reject(
                        decidedByUserId: $command->actor->getActorUserId(),
                        decidedByDisplayName: $command->actor->getDisplayName(),
                        decidedAt: $now,
                        decisionReason: $command->decisionReason,
                    );
                } else {
                    throw new AbsenceRequestsValidationException('Ungueltige Entscheidung (genehmigen oder ablehnen erwartet).');
                }
            } catch (\InvalidArgumentException $exception) {
                throw new AbsenceRequestsValidationException($exception->getMessage(), previous: $exception);
            }

            $this->remoteWorkRequestRepository->save($request);

            return [$request, $requiresLeadApproval];
        };

        if ($this->entityManager !== null) {
            $connection = $this->entityManager->getConnection();
            $connection->beginTransaction();

            try {
                /** @var array{0: RemoteWorkAuthorizationRequestEntity, 1: bool} $committed */
                $committed = $executeDecision();
                $this->entityManager->flush();
                $connection->commit();
            } catch (\Throwable $exception) {
                if ($connection->isTransactionActive()) {
                    $connection->rollBack();
                }

                throw $exception;
            }
        } else {
            /** @var array{0: RemoteWorkAuthorizationRequestEntity, 1: bool} $committed */
            $committed = $executeDecision();
        }

        [$request, $requiresLeadApproval] = $committed;

        $isApproved = $command->decision === DecideRemoteWorkRequestCommand::DECISION_APPROVE;
        if ($requiresLeadApproval && $this->auditRecorder !== null) {
            try {
                $this->auditRecorder->recordAuditEvent(
                    actor: $command->actor,
                    action: $isApproved ? 'lead_approval.request_approved' : 'lead_approval.request_rejected',
                    targetType: 'remote_work_request',
                    targetId: $request->getId(),
                    metadata: [
                        'facility_id' => $facility->id->toString(),
                        'request_type' => 'remote_work',
                        'request_id' => $request->getId(),
                        'requester_staff_id' => $request->getStaffIdString(),
                        'requester_user_id' => $request->getRequestedByUserId()->toString(),
                        'decision_reason' => $command->decisionReason,
                        'is_admin_override' => $command->actor->isSystemAdmin(),
                        'emergency_fallback_active' => $this->leadApprovalPolicy?->isEmergencyFallbackActive($facility->id) ?? false,
                    ],
                );
            } catch (\Throwable $exception) {
                $this->logger?->error('Post-commit audit logging failed after remote work decision: {message}', [
                    'requestId' => $request->getId(),
                    'message' => $exception->getMessage(),
                ]);
            }
        }

        if ($this->notificationDispatcher !== null) {
            try {
                $recipientUserId = $this->recipientLookup?->findUserIdForLinkedStaff($facility->id, $request->getStaffId())
                    ?? $request->getRequestedByUserId();
                $trimmedReason = $command->decisionReason !== null ? trim($command->decisionReason) : '';
                $reasonSuffix = $trimmedReason !== '' ? sprintf(' Hinweis: %s', $trimmedReason) : '';

                $this->notificationDispatcher->dispatch(new NotificationDispatchItem(
                    recipientUserId: $recipientUserId,
                    facilityId: $facility->id,
                    type: $isApproved ? NotificationType::RemoteWorkApproved : NotificationType::RemoteWorkRejected,
                    title: $isApproved ? 'Homeoffice / Telearbeit freigeschaltet' : 'Homeoffice-Antrag abgelehnt',
                    body: $isApproved
                        ? sprintf(
                            '%s hat Homeoffice / Telearbeit fuer Ihr Profil freigeschaltet. Sie koennen ab sofort Arbeitsbloecke als Homeoffice stempeln.%s',
                            $command->actor->getDisplayName(),
                            $reasonSuffix,
                        )
                        : sprintf(
                            '%s hat Ihren Antrag auf Freischaltung fuer Homeoffice / Telearbeit abgelehnt.%s',
                            $command->actor->getDisplayName(),
                            $reasonSuffix,
                        ),
                    actionUrl: $isApproved
                        ? sprintf('/facilities/%s/time-tracking', $facility->id->toString())
                        : sprintf('/facilities/%s/requests?tab=requests', $facility->id->toString()),
                ));
            } catch (\Throwable $exception) {
                $this->logger?->error('Post-commit notification dispatch failed after remote work decision: {message}', [
                    'requestId' => $request->getId(),
                    'message' => $exception->getMessage(),
                ]);
            }
        }

        return $request;
    }
}
