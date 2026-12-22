<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Application\Cancellation;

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
use App\SharedKernel\Domain\ClockInterface;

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
    ) {
    }

    public function handle(DecideAbsenceCancellationCommand $command): AbsenceRequestEntity
    {
        $facility = $this->facilityDirectory->findSummaryById($command->facilityId);
        if ($facility === null) {
            throw new AbsenceRequestsNotFoundException('Einrichtung wurde nicht gefunden.');
        }

        if (!$this->accessPolicy->canManageRequests($command->actor, $facility)) {
            throw new AbsenceRequestsAccessDeniedException('Keine Berechtigung zum Entscheiden ueber Ruecknahme-Antraege.');
        }

        $request = $this->absenceRequestRepository->findById($command->requestId);
        if ($request === null || !$request->getFacilityId()->equals($command->facilityId)) {
            throw new AbsenceRequestsNotFoundException('Abwesenheitsantrag wurde nicht gefunden.');
        }

        $now = $this->clock->now();

        try {
            if ($command->decision === DecideAbsenceCancellationCommand::DECISION_APPROVE) {
                $request->approveCancellation(
                    decidedByUserId: $command->actor->getActorUserId(),
                    decidedByDisplayName: $command->actor->getDisplayName(),
                    decidedAt: $now,
                    decisionReason: $command->decisionReason,
                );
                $this->workspaceSupport->revertRequestFromWorkspace($request, $facility);
            } elseif ($command->decision === DecideAbsenceCancellationCommand::DECISION_REJECT) {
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

        if ($this->notificationDispatcher !== null) {
            $recipientUserId = $this->recipientLookup?->findUserIdForLinkedStaff($facility->id, $request->getStaffId())
                ?? $request->getRequestedByUserId();
            $isApproved = $command->decision === DecideAbsenceCancellationCommand::DECISION_APPROVE;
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
        }

        return $request;
    }
}
