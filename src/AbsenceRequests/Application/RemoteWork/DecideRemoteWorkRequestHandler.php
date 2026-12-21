<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Application\RemoteWork;

use App\AbsenceRequests\Application\AbsenceRequestsAccessDeniedException;
use App\AbsenceRequests\Application\AbsenceRequestsNotFoundException;
use App\AbsenceRequests\Application\AbsenceRequestsValidationException;
use App\AbsenceRequests\Application\Port\RemoteWorkRequestRepositoryInterface;
use App\AbsenceRequests\Application\Security\AbsenceRequestsAccessPolicy;
use App\AbsenceRequests\Application\Support\WorkspaceAbsenceSupport;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\RemoteWorkAuthorizationRequestEntity;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Identity\FacilityNotificationRecipientLookupInterface;
use App\Contracts\Notifications\NotificationDispatcherInterface;
use App\Contracts\Notifications\NotificationDispatchItem;
use App\Contracts\Notifications\NotificationType;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\SharedKernel\Domain\ClockInterface;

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
    ) {
    }

    public function handle(DecideRemoteWorkRequestCommand $command): RemoteWorkAuthorizationRequestEntity
    {
        $facility = $this->facilityDirectory->findSummaryById($command->facilityId);
        if ($facility === null) {
            throw new AbsenceRequestsNotFoundException('Einrichtung wurde nicht gefunden.');
        }

        if (!$this->accessPolicy->canManageRequests($command->actor, $facility)) {
            throw new AbsenceRequestsAccessDeniedException('Keine Berechtigung zum Entscheiden ueber Homeoffice-Freigabeantraege.');
        }

        $request = $this->remoteWorkRequestRepository->findById($command->requestId);
        if ($request === null || !$request->getFacilityId()->equals($command->facilityId)) {
            throw new AbsenceRequestsNotFoundException('Homeoffice-Freigabeantrag wurde nicht gefunden.');
        }

        $now = $this->clock->now();

        try {
            if ($command->decision === DecideRemoteWorkRequestCommand::DECISION_APPROVE) {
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
                        $this->workspaceRepository->save($snapshot->withStaffMembers($updatedStaff));
                    }
                }
            } elseif ($command->decision === DecideRemoteWorkRequestCommand::DECISION_REJECT) {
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

        if ($this->notificationDispatcher !== null) {
            $recipientUserId = $this->recipientLookup?->findUserIdForLinkedStaff($facility->id, $request->getStaffId())
                ?? $request->getRequestedByUserId();
            $isApproved = $command->decision === DecideRemoteWorkRequestCommand::DECISION_APPROVE;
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
        }

        return $request;
    }
}
