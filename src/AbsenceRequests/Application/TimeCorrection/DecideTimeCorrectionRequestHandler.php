<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Application\TimeCorrection;

use App\AbsenceRequests\Application\AbsenceRequestsAccessDeniedException;
use App\AbsenceRequests\Application\AbsenceRequestsNotFoundException;
use App\AbsenceRequests\Application\AbsenceRequestsValidationException;
use App\AbsenceRequests\Application\Port\TimeCorrectionRequestRepositoryInterface;
use App\AbsenceRequests\Application\Security\AbsenceRequestsAccessPolicy;
use App\AbsenceRequests\Application\Support\WorkspaceAbsenceSupport;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\TimeCorrectionRequestEntity;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Identity\FacilityNotificationRecipientLookupInterface;
use App\Contracts\Notifications\NotificationDispatcherInterface;
use App\Contracts\Notifications\NotificationDispatchItem;
use App\Contracts\Notifications\NotificationType;
use App\Contracts\Reporting\TimesheetSignatureChangeNotifierInterface;
use App\Contracts\Security\LeadApprovalPolicyInterface;
use App\Contracts\Security\SecurityAuditRecorderInterface;
use App\Contracts\TimeTracking\ApplyApprovedTimeCorrectionInterface;
use App\Contracts\TimeTracking\ApprovedTimeCorrectionInput;
use App\SharedKernel\Domain\ClockInterface;

final readonly class DecideTimeCorrectionRequestHandler
{
    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private TimeCorrectionRequestRepositoryInterface $correctionRepository,
        private WorkspaceAbsenceSupport $workspaceSupport,
        private ApplyApprovedTimeCorrectionInterface $applyApprovedTimeCorrection,
        private ClockInterface $clock,
        private AbsenceRequestsAccessPolicy $accessPolicy = new AbsenceRequestsAccessPolicy(),
        private ?NotificationDispatcherInterface $notificationDispatcher = null,
        private ?FacilityNotificationRecipientLookupInterface $recipientLookup = null,
        private ?LeadApprovalPolicyInterface $leadApprovalPolicy = null,
        private ?SecurityAuditRecorderInterface $auditRecorder = null,
        private ?TimesheetSignatureChangeNotifierInterface $signatureChangeNotifier = null,
    ) {
    }

    public function handle(DecideTimeCorrectionRequestCommand $command): TimeCorrectionRequestEntity
    {
        $facility = $this->facilityDirectory->findSummaryById($command->facilityId);
        if ($facility === null) {
            throw new AbsenceRequestsNotFoundException('Einrichtung wurde nicht gefunden.');
        }

        if (!$this->accessPolicy->canDecideAnyTimeCorrection($command->actor, $facility)) {
            throw new AbsenceRequestsAccessDeniedException('Keine Berechtigung zum Entscheiden ueber Arbeitszeitkorrektur-Antraege.');
        }

        if (!$facility->timeTrackingEnabled) {
            throw new AbsenceRequestsValidationException('Die Live-Stempeluhr ist fuer diese Einrichtung derzeit nicht aktiviert.');
        }

        $request = $this->correctionRepository->findById($command->requestId);
        if ($request === null || !$request->getFacilityId()->equals($command->facilityId)) {
            throw new AbsenceRequestsNotFoundException('Arbeitszeitkorrektur-Antrag wurde nicht gefunden.');
        }

        $workYear = (int) $request->getWorkDate()->format('Y');
        $snapshots = $this->workspaceSupport->loadSnapshotsForYears(
            $command->facilityId,
            array_values(array_unique([$workYear, $facility->planningYear])),
        );
        $staff = $this->workspaceSupport->findStaffMember($snapshots, $request->getStaffId());

        $requiresLeadApproval = $this->leadApprovalPolicy?->requiresLeadApprovalForStaff($facility->id, $request->getStaffId()) ?? false;
        if (!$this->accessPolicy->canDecideTimeCorrectionForStaff($command->actor, $facility, $staff?->areaId, $request->getStaffId())) {
            throw new AbsenceRequestsAccessDeniedException($requiresLeadApproval ? 'Arbeitszeitkorrekturen der Einrichtungsleitung duerfen bei aktiver Freigabepflicht ausschliesslich durch zugewiesene Freigeber entschieden werden.' : 'Keine Berechtigung fuer Arbeitszeitkorrekturen ausserhalb Ihrer zugewiesenen Bereiche.');
        }

        $now = $this->clock->now();

        try {
            if ($command->decision === DecideTimeCorrectionRequestCommand::DECISION_APPROVE) {
                $request->approve(
                    decidedByUserId: $command->actor->getActorUserId(),
                    decidedByDisplayName: $command->actor->getDisplayName(),
                    decidedAt: $now,
                    decisionReason: $command->decisionReason,
                );

                $this->applyApprovedTimeCorrection->applyApprovedCorrection(new ApprovedTimeCorrectionInput(
                    facilityId: $command->facilityId,
                    staffId: $request->getStaffId(),
                    workDateIso: $request->getWorkDateIso(),
                    proposedStartHour: $request->getProposedStartHour(),
                    proposedStartMinute: $request->getProposedStartMinute(),
                    proposedEndHour: $request->getProposedEndHour(),
                    proposedEndMinute: $request->getProposedEndMinute(),
                    proposedBreakMinutes: $request->getProposedBreakMinutes(),
                    employeeReason: $request->getReason(),
                    approvedByUserId: $command->actor->getActorUserId(),
                    approvedByDisplayName: $command->actor->getDisplayName(),
                    correctionRequestId: $request->getId(),
                    proposedEndsNextDay: $request->isProposedEndsNextDay(),
                ));
            } elseif ($command->decision === DecideTimeCorrectionRequestCommand::DECISION_REJECT) {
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

        $this->correctionRepository->save($request);

        $isApproved = $command->decision === DecideTimeCorrectionRequestCommand::DECISION_APPROVE;
        if ($isApproved) {
            $workDate = $request->getWorkDate();
            $this->signatureChangeNotifier?->notifyMonthDataChanged(
                facilityId: $command->facilityId,
                staffId: $request->getStaffId(),
                year: (int) $workDate->format('Y'),
                month: (int) $workDate->format('n'),
                source: 'absence_requests.time_correction_approved',
                actor: $command->actor,
                metadata: [
                    'work_date' => $request->getWorkDateIso(),
                    'correction_request_id' => $request->getId(),
                ],
            );

            if ($request->isProposedEndsNextDay()) {
                $nextDay = $workDate->modify('+1 day');
                if ($nextDay->format('Y-m') !== $workDate->format('Y-m')) {
                    $this->signatureChangeNotifier?->notifyMonthDataChanged(
                        facilityId: $command->facilityId,
                        staffId: $request->getStaffId(),
                        year: (int) $nextDay->format('Y'),
                        month: (int) $nextDay->format('n'),
                        source: 'absence_requests.time_correction_approved',
                        actor: $command->actor,
                        metadata: [
                            'work_date' => $request->getWorkDateIso(),
                            'spillover_date' => $nextDay->format('Y-m-d'),
                            'overnight_spillover' => true,
                            'correction_request_id' => $request->getId(),
                        ],
                    );
                }
            }
        }
        if ($requiresLeadApproval) {
            $this->auditRecorder?->recordAuditEvent(
                actor: $command->actor,
                action: $isApproved ? 'lead_approval.request_approved' : 'lead_approval.request_rejected',
                targetType: 'time_correction_request',
                targetId: $request->getId(),
                metadata: [
                    'facility_id' => $facility->id->toString(),
                    'request_type' => 'time_correction',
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
            $dateLabel = $request->getWorkDate()->format('d.m.Y');
            $proposedTimes = $request->getProposedTimeRangeFormatted();
            $trimmedReason = $command->decisionReason !== null ? trim($command->decisionReason) : '';
            $reasonSuffix = $trimmedReason !== '' ? sprintf(' Grund: %s', $trimmedReason) : '';

            $this->notificationDispatcher->dispatch(new NotificationDispatchItem(
                recipientUserId: $recipientUserId,
                facilityId: $facility->id,
                type: $isApproved ? NotificationType::TimeCorrectionApproved : NotificationType::TimeCorrectionRejected,
                title: sprintf('Zeitkorrektur %s (%s)', $isApproved ? 'genehmigt' : 'abgelehnt', $dateLabel),
                body: sprintf(
                    '%s hat Ihre Zeitkorrektur fuer %s (%s) %s.%s',
                    $command->actor->getDisplayName(),
                    $dateLabel,
                    $proposedTimes,
                    $isApproved ? 'genehmigt' : 'abgelehnt',
                    $reasonSuffix,
                ),
                actionUrl: sprintf('/facilities/%s/schedule/changes#own-time-corrections', $facility->id->toString()),
            ));
        }

        return $request;
    }
}
