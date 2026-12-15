<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Application\TimeCorrection;

use App\AbsenceRequests\Application\AbsenceRequestsAccessDeniedException;
use App\AbsenceRequests\Application\AbsenceRequestsDatabaseRequiredException;
use App\AbsenceRequests\Application\AbsenceRequestsNotFoundException;
use App\AbsenceRequests\Application\AbsenceRequestsValidationException;
use App\AbsenceRequests\Application\Port\TimeCorrectionRequestRepositoryInterface;
use App\AbsenceRequests\Application\Security\AbsenceRequestsAccessPolicy;
use App\AbsenceRequests\Application\Support\WorkspaceAbsenceSupport;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\TimeCorrectionRequestEntity;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilityStorageMode;
use App\Contracts\Identity\FacilityNotificationRecipientLookupInterface;
use App\Contracts\Notifications\NotificationDispatcherInterface;
use App\Contracts\Notifications\NotificationDispatchItem;
use App\Contracts\Notifications\NotificationType;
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

        if ($facility->storageMode !== FacilityStorageMode::Database) {
            throw new AbsenceRequestsDatabaseRequiredException('Arbeitszeitkorrektur-Antraege erfordern den Datenbank-Modus.');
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

        if (!$this->accessPolicy->canDecideTimeCorrectionForStaff($command->actor, $facility, $staff?->areaId)) {
            throw new AbsenceRequestsAccessDeniedException('Keine Berechtigung fuer Arbeitszeitkorrekturen ausserhalb Ihrer zugewiesenen Bereiche.');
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

        if ($this->notificationDispatcher !== null) {
            $recipientUserId = $this->recipientLookup?->findUserIdForLinkedStaff($facility->id, $request->getStaffId())
                ?? $request->getRequestedByUserId();
            $isApproved = $command->decision === DecideTimeCorrectionRequestCommand::DECISION_APPROVE;
            $dateLabel = $request->getWorkDate()->format('d.m.Y');
            $proposedTimes = sprintf(
                '%02d:%02d-%02d:%02d',
                $request->getProposedStartHour(),
                $request->getProposedStartMinute(),
                $request->getProposedEndHour(),
                $request->getProposedEndMinute(),
            );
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
                actionUrl: sprintf('/facilities/%s/requests', $facility->id->toString()),
            ));
        }

        return $request;
    }
}
