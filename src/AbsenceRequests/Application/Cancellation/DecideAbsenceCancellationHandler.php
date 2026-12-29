<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Application\Cancellation;

use App\AbsenceRequests\Application\AbsenceRequestsAccessDeniedException;
use App\AbsenceRequests\Application\AbsenceRequestsNotFoundException;
use App\AbsenceRequests\Application\AbsenceRequestsValidationException;
use App\AbsenceRequests\Application\Port\AbsenceRequestRepositoryInterface;
use App\AbsenceRequests\Application\Security\AbsenceRequestsAccessPolicy;
use App\AbsenceRequests\Application\Support\WorkspaceAbsenceSupport;
use App\AbsenceRequests\Domain\AbsenceRequestStatus;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\AbsenceRequestEntity;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Identity\FacilityNotificationRecipientLookupInterface;
use App\Contracts\Notifications\NotificationDispatcherInterface;
use App\Contracts\Notifications\NotificationDispatchItem;
use App\Contracts\Notifications\NotificationType;
use App\Contracts\Reporting\TimesheetSignatureChangeNotifierInterface;
use App\Contracts\Security\LeadApprovalPolicyInterface;
use App\Contracts\Security\SecurityAuditRecorderInterface;
use App\SharedKernel\Domain\ClockInterface;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

final readonly class DecideAbsenceCancellationHandler
{
    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private AbsenceRequestRepositoryInterface $absenceRequestRepository,
        private WorkspaceAbsenceSupport $workspaceSupport,
        private ClockInterface $clock,
        private AbsenceRequestsAccessPolicy $accessPolicy = new AbsenceRequestsAccessPolicy(),
        private ?NotificationDispatcherInterface $notificationDispatcher = null,
        private ?FacilityNotificationRecipientLookupInterface $recipientLookup = null,
        private ?LeadApprovalPolicyInterface $leadApprovalPolicy = null,
        private ?SecurityAuditRecorderInterface $auditRecorder = null,
        private ?TimesheetSignatureChangeNotifierInterface $signatureChangeNotifier = null,
        private ?EntityManagerInterface $entityManager = null,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function handle(DecideAbsenceCancellationCommand $command): AbsenceRequestEntity
    {
        $facility = $this->facilityDirectory->findSummaryById($command->facilityId);
        if ($facility === null) {
            throw new AbsenceRequestsNotFoundException('Einrichtung wurde nicht gefunden.');
        }

        if (!$this->accessPolicy->canAccessApprovalsQueue($command->actor, $facility)) {
            throw new AbsenceRequestsAccessDeniedException('Keine Berechtigung zum Entscheiden ueber Ruecknahme-Antraege.');
        }

        $now = $this->clock->now();

        $executeDecision = function () use ($command, $facility, $now): array {
            $request = $this->absenceRequestRepository->findByIdForUpdate($command->requestId);
            if ($request === null || !$request->getFacilityId()->equals($command->facilityId)) {
                throw new AbsenceRequestsNotFoundException('Abwesenheitsantrag wurde nicht gefunden.');
            }

            $requiresLeadApproval = $this->leadApprovalPolicy?->requiresLeadApprovalForStaff($facility->id, $request->getStaffId()) ?? false;
            if (!$this->accessPolicy->canDecideAbsenceRequestForStaff($command->actor, $facility, $request->getStaffId())) {
                throw new AbsenceRequestsAccessDeniedException($requiresLeadApproval ? 'Ruecknahme-Antraege der Einrichtungsleitung duerfen bei aktiver Freigabepflicht ausschliesslich durch zugewiesene Freigeber entschieden werden.' : 'Keine Berechtigung zum Entscheiden ueber Ruecknahme-Antraege.');
            }

            $revertedDays = 0;

            try {
                if ($command->decision === DecideAbsenceCancellationCommand::DECISION_APPROVE) {
                    if ($request->getStatus() !== AbsenceRequestStatus::CancellationRequested) {
                        throw new AbsenceRequestsValidationException('Fuer diesen Antrag liegt kein offener Ruecknahme-Antrag vor.');
                    }

                    $request->approveCancellation(
                        decidedByUserId: $command->actor->getActorUserId(),
                        decidedByDisplayName: $command->actor->getDisplayName(),
                        decidedAt: $now,
                        decisionReason: $command->decisionReason,
                    );
                    $revertedDays = $this->workspaceSupport->revertRequestFromWorkspace($request, $facility);
                } elseif ($command->decision === DecideAbsenceCancellationCommand::DECISION_REJECT) {
                    if ($request->getStatus() !== AbsenceRequestStatus::CancellationRequested) {
                        throw new AbsenceRequestsValidationException('Fuer diesen Antrag liegt kein offener Ruecknahme-Antrag vor.');
                    }

                    $request->rejectCancellation(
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

            $this->absenceRequestRepository->save($request);

            return [$request, $requiresLeadApproval, $revertedDays];
        };

        if ($this->entityManager !== null) {
            $connection = $this->entityManager->getConnection();
            $connection->beginTransaction();

            try {
                /** @var array{0: AbsenceRequestEntity, 1: bool, 2: int} $committed */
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
            /** @var array{0: AbsenceRequestEntity, 1: bool, 2: int} $committed */
            $committed = $executeDecision();
        }

        [$request, $requiresLeadApproval, $revertedDays] = $committed;

        $isApproved = $command->decision === DecideAbsenceCancellationCommand::DECISION_APPROVE;
        if ($isApproved && $revertedDays > 0 && $this->signatureChangeNotifier !== null) {
            try {
                /** @var array<string, array{0: int, 1: int}> $affectedMonths */
                $affectedMonths = [];
                $cursor = $request->getStartDate()->setTime(0, 0, 0);
                $end = $request->getEndDate()->setTime(0, 0, 0);
                while ($cursor <= $end) {
                    $y = (int) $cursor->format('Y');
                    $m = (int) $cursor->format('n');
                    $affectedMonths[sprintf('%04d-%02d', $y, $m)] = [$y, $m];
                    $cursor = $cursor->modify('+1 day');
                }
                foreach ($affectedMonths as [$affectedYear, $affectedMonth]) {
                    $this->signatureChangeNotifier->notifyMonthDataChanged(
                        facilityId: $facility->id,
                        staffId: $request->getStaffId(),
                        year: $affectedYear,
                        month: $affectedMonth,
                        source: 'absence_requests.approve_cancellation',
                        actor: $command->actor,
                    );
                }
            } catch (\Throwable $exception) {
                $this->logger?->error('Post-commit signature change notification failed after cancellation decision: {message}', [
                    'requestId' => $request->getId(),
                    'message' => $exception->getMessage(),
                ]);
            }
        }
        if ($requiresLeadApproval && $this->auditRecorder !== null) {
            try {
                $this->auditRecorder->recordAuditEvent(
                    actor: $command->actor,
                    action: $isApproved ? 'lead_approval.request_approved' : 'lead_approval.request_rejected',
                    targetType: 'absence_cancellation',
                    targetId: $request->getId(),
                    metadata: [
                        'facility_id' => $facility->id->toString(),
                        'request_type' => 'absence_cancellation',
                        'request_id' => $request->getId(),
                        'requester_staff_id' => $request->getStaffIdString(),
                        'requester_user_id' => $request->getRequestedByUserId()->toString(),
                        'decision_reason' => $command->decisionReason,
                        'is_admin_override' => $command->actor->isSystemAdmin(),
                        'emergency_fallback_active' => $this->leadApprovalPolicy?->isEmergencyFallbackActive($facility->id) ?? false,
                    ],
                );
            } catch (\Throwable $exception) {
                $this->logger?->error('Post-commit audit logging failed after cancellation decision: {message}', [
                    'requestId' => $request->getId(),
                    'message' => $exception->getMessage(),
                ]);
            }
        }

        if ($this->notificationDispatcher !== null) {
            try {
                $recipientUserId = $this->recipientLookup?->findUserIdForLinkedStaff($facility->id, $request->getStaffId())
                    ?? $request->getRequestedByUserId();
                $dateRange = $request->getStartDateIso() === $request->getEndDateIso()
                    ? $request->getStartDate()->format('d.m.Y')
                    : sprintf('%s - %s', $request->getStartDate()->format('d.m.Y'), $request->getEndDate()->format('d.m.Y'));
                $trimmedReason = $command->decisionReason !== null ? trim($command->decisionReason) : '';
                $reasonSuffix = $trimmedReason !== '' ? sprintf(' Grund: %s', $trimmedReason) : '';

                $this->notificationDispatcher->dispatch(new NotificationDispatchItem(
                    recipientUserId: $recipientUserId,
                    facilityId: $facility->id,
                    type: $isApproved ? NotificationType::AbsenceCancellationApproved : NotificationType::AbsenceCancellationRejected,
                    title: sprintf('Ruecknahme %s (%s)', $isApproved ? 'genehmigt' : 'abgelehnt', $dateRange),
                    body: $isApproved
                        ? sprintf(
                            '%s hat die Ruecknahme Ihrer Abwesenheit (%s, %s) genehmigt. Der Eintrag wurde aus dem Dienstplan entfernt und Ihr Kontingent wieder gutgeschrieben.%s',
                            $command->actor->getDisplayName(),
                            $request->getEffectiveLabel(),
                            $dateRange,
                            $reasonSuffix,
                        )
                        : sprintf(
                            '%s hat die Ruecknahme Ihrer Abwesenheit (%s, %s) abgelehnt. Die genehmigte Abwesenheit bleibt bestehen.%s',
                            $command->actor->getDisplayName(),
                            $request->getEffectiveLabel(),
                            $dateRange,
                            $reasonSuffix,
                        ),
                    actionUrl: sprintf('/facilities/%s/requests', $facility->id->toString()),
                ));
            } catch (\Throwable $exception) {
                $this->logger?->error('Post-commit notification dispatch failed after cancellation decision: {message}', [
                    'requestId' => $request->getId(),
                    'message' => $exception->getMessage(),
                ]);
            }
        }

        return $request;
    }
}
