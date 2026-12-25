<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Application\DecideAbsenceRequest;

use App\AbsenceRequests\Application\AbsenceRequestsAccessDeniedException;
use App\AbsenceRequests\Application\AbsenceRequestsNotFoundException;
use App\AbsenceRequests\Application\AbsenceRequestsValidationException;
use App\AbsenceRequests\Application\Port\AbsenceRequestRepositoryInterface;
use App\AbsenceRequests\Application\Security\AbsenceRequestsAccessPolicy;
use App\AbsenceRequests\Application\Support\WorkspaceAbsenceSupport;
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

final readonly class DecideAbsenceRequestHandler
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
    ) {
    }

    public function handle(DecideAbsenceRequestCommand $command): AbsenceRequestEntity
    {
        $facility = $this->facilityDirectory->findSummaryById($command->facilityId);
        if ($facility === null) {
            throw new AbsenceRequestsNotFoundException('Einrichtung wurde nicht gefunden.');
        }

        if (!$this->accessPolicy->canAccessApprovalsQueue($command->actor, $facility)) {
            throw new AbsenceRequestsAccessDeniedException('Keine Berechtigung zum Genehmigen oder Ablehnen von Antraegen.');
        }

        $request = $this->absenceRequestRepository->findById($command->requestId);
        if ($request === null || !$request->getFacilityId()->equals($command->facilityId)) {
            throw new AbsenceRequestsNotFoundException('Abwesenheitsantrag wurde nicht gefunden.');
        }

        $requiresLeadApproval = $this->leadApprovalPolicy?->requiresLeadApprovalForStaff($facility->id, $request->getStaffId()) ?? false;
        if (!$this->accessPolicy->canDecideAbsenceRequestForStaff($command->actor, $facility, $request->getStaffId())) {
            throw new AbsenceRequestsAccessDeniedException($requiresLeadApproval ? 'Antraege der Einrichtungsleitung duerfen bei aktiver Freigabepflicht ausschliesslich durch zugewiesene Freigeber entschieden werden.' : 'Keine Berechtigung zum Genehmigen oder Ablehnen von Antraegen.');
        }

        $now = $this->clock->now();

        try {
            if ($command->decision === DecideAbsenceRequestCommand::DECISION_APPROVE) {
                $request->approve(
                    decidedByUserId: $command->actor->getActorUserId(),
                    decidedByDisplayName: $command->actor->getDisplayName(),
                    decidedAt: $now,
                    decisionReason: $command->decisionReason,
                );
                $this->workspaceSupport->applyRequestToWorkspace($request, $facility);
            } elseif ($command->decision === DecideAbsenceRequestCommand::DECISION_REJECT) {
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

        $this->absenceRequestRepository->save($request);

        $isApproved = $command->decision === DecideAbsenceRequestCommand::DECISION_APPROVE;
        if ($isApproved && $this->signatureChangeNotifier !== null) {
            $cursor = $request->getStartDate()->modify('first day of this month');
            $endMonth = $request->getEndDate()->modify('first day of this month');
            while ($cursor <= $endMonth) {
                $this->signatureChangeNotifier->notifyMonthDataChanged(
                    facilityId: $facility->id,
                    staffId: $request->getStaffId(),
                    year: (int) $cursor->format('Y'),
                    month: (int) $cursor->format('n'),
                    source: 'absence_requests.absence_approved',
                    actor: $command->actor,
                    metadata: [
                        'absence_request_id' => $request->getId(),
                        'start_date' => $request->getStartDateIso(),
                        'end_date' => $request->getEndDateIso(),
                    ],
                );
                $cursor = $cursor->modify('+1 month');
            }
        }
        if ($requiresLeadApproval) {
            $this->auditRecorder?->recordAuditEvent(
                actor: $command->actor,
                action: $isApproved ? 'lead_approval.request_approved' : 'lead_approval.request_rejected',
                targetType: 'absence_request',
                targetId: $request->getId(),
                metadata: [
                    'facility_id' => $facility->id->toString(),
                    'request_type' => 'absence_request',
                    'request_id' => $request->getId(),
                    'requester_staff_id' => $request->getStaffIdString(),
                    'requester_user_id' => $request->getRequestedByUserId()->toString(),
                    'decision_reason' => $command->decisionReason,
                    'is_admin_override' => $command->actor->isSystemAdmin(),
                    'emergency_fallback_active' => $this->leadApprovalPolicy->isEmergencyFallbackActive($facility->id),
                ],
            );
        }

        if ($this->notificationDispatcher !== null) {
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
                type: $isApproved ? NotificationType::AbsenceRequestApproved : NotificationType::AbsenceRequestRejected,
                title: sprintf('%s %s (%s)', $request->getEffectiveLabel(), $isApproved ? 'genehmigt' : 'abgelehnt', $dateRange),
                body: sprintf(
                    '%s hat Ihren Antrag (%s, %s) %s.%s',
                    $command->actor->getDisplayName(),
                    $request->getEffectiveLabel(),
                    $dateRange,
                    $isApproved ? 'genehmigt' : 'abgelehnt',
                    $reasonSuffix,
                ),
                actionUrl: sprintf('/facilities/%s/requests', $facility->id->toString()),
            ));
        }

        return $request;
    }
}
