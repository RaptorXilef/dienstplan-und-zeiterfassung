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
use App\Contracts\Security\LeadApprovalPolicyInterface;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\IdGeneratorInterface;
use App\SharedKernel\Domain\UserId;

final readonly class SubmitRemoteWorkRequestHandler
{
    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private RemoteWorkRequestRepositoryInterface $remoteWorkRequestRepository,
        private WorkspaceAbsenceSupport $workspaceSupport,
        private ClockInterface $clock,
        private IdGeneratorInterface $idGenerator,
        private AbsenceRequestsAccessPolicy $accessPolicy = new AbsenceRequestsAccessPolicy(),
        private ?NotificationDispatcherInterface $notificationDispatcher = null,
        private ?FacilityNotificationRecipientLookupInterface $recipientLookup = null,
        private ?LeadApprovalPolicyInterface $leadApprovalPolicy = null,
    ) {
    }

    public function handle(SubmitRemoteWorkRequestCommand $command): RemoteWorkAuthorizationRequestEntity
    {
        $facility = $this->facilityDirectory->findSummaryById($command->facilityId);
        if ($facility === null) {
            throw new AbsenceRequestsNotFoundException('Einrichtung wurde nicht gefunden.');
        }

        if (!$this->accessPolicy->canSubmitOwn($command->actor, $facility)) {
            throw new AbsenceRequestsAccessDeniedException('Keine Berechtigung zum Beantragen einer Homeoffice-Freischaltung.');
        }

        $linkedStaffId = $command->actor->getLinkedStaffId();
        if ($linkedStaffId === null) {
            throw new AbsenceRequestsAccessDeniedException('Ihrem Benutzerkonto ist kein Mitarbeiterdatensatz zugeordnet.');
        }

        $todayYear = (int) $this->clock->today()->format('Y');
        $snapshots = $this->workspaceSupport->loadSnapshotsForYears(
            $command->facilityId,
            array_values(array_unique([$facility->planningYear, $todayYear])),
        );
        $staff = $this->workspaceSupport->findStaffMember($snapshots, $linkedStaffId);

        if ($staff !== null && $staff->remoteWorkAllowed) {
            throw new AbsenceRequestsValidationException('Homeoffice / Telearbeit ist fuer Ihr Mitarbeiterprofil bereits freigeschaltet.');
        }

        if ($this->remoteWorkRequestRepository->hasPendingForStaff($command->facilityId, $linkedStaffId)) {
            throw new AbsenceRequestsValidationException('Es liegt bereits eine offene Homeoffice-Anfrage vor (wartet auf Freigabe durch die Leitung).');
        }

        try {
            $entity = new RemoteWorkAuthorizationRequestEntity(
                id: $this->idGenerator->generateUuidV7(),
                facilityId: $command->facilityId,
                staffId: $linkedStaffId,
                requestedByUserId: $command->actor->getActorUserId(),
                reason: $command->reason,
                createdAt: $this->clock->now(),
            );
        } catch (\InvalidArgumentException $exception) {
            throw new AbsenceRequestsValidationException($exception->getMessage(), previous: $exception);
        }

        $this->remoteWorkRequestRepository->save($entity);

        if ($this->notificationDispatcher !== null) {
            $requiresLeadApproval = $this->leadApprovalPolicy?->requiresLeadApprovalForStaff($facility->id, $linkedStaffId) ?? false;
            $isEmergencyFallback = false;

            if ($requiresLeadApproval) {
                $assignedApprovers = $this->leadApprovalPolicy->assignedApproverUserIds($facility->id);
                $isEmergencyFallback = $assignedApprovers === [];
                $recipientIds = $isEmergencyFallback
                    ? $this->leadApprovalPolicy->emergencyFallbackAdminUserIds()
                    : $this->mergeOptInAdmins($assignedApprovers);
            } elseif ($this->recipientLookup !== null) {
                $recipientIds = $this->recipientLookup->findPlannerAndLeitungUserIds($facility->id, $staff?->areaId);
            } else {
                $recipientIds = [];
            }

            $requesterUserId = $command->actor->getActorUserId();
            $staffName = $staff->displayName ?? $command->actor->getDisplayName();
            $reasonSuffix = $entity->getReason() !== null ? sprintf(' Hinweis: %s', $entity->getReason()) : '';
            $fallbackSuffix = $isEmergencyFallback
                ? ' Hinweis: Aktuell ist kein aktiver Freigeber zugewiesen (Notfall-Fallback).'
                : '';

            foreach ($recipientIds as $recipientUserId) {
                if ($recipientUserId->equals($requesterUserId)) {
                    continue;
                }

                $this->notificationDispatcher->dispatch(new NotificationDispatchItem(
                    recipientUserId: $recipientUserId,
                    facilityId: $facility->id,
                    type: $isEmergencyFallback ? NotificationType::LeadApprovalEmergencyFallback : NotificationType::RemoteWorkRequested,
                    title: sprintf('Homeoffice-Freischaltung beantragt (%s)', $staffName),
                    body: sprintf(
                        '%s beantragt die Freischaltung fuer Homeoffice / Telearbeit in der Stempeluhr.%s%s',
                        $staffName,
                        $reasonSuffix,
                        $fallbackSuffix,
                    ),
                    actionUrl: sprintf('/facilities/%s/requests?tab=approvals', $facility->id->toString()),
                ));
            }
        }

        return $entity;
    }

    /**
     * @param list<UserId> $recipients
     *
     * @return list<UserId>
     */
    private function mergeOptInAdmins(array $recipients): array
    {
        $merged = [];
        foreach ($recipients as $userId) {
            $merged[$userId->toString()] = $userId;
        }

        if ($this->recipientLookup !== null) {
            foreach ($this->recipientLookup->findOptInAdminUserIds() as $adminUserId) {
                $merged[$adminUserId->toString()] = $adminUserId;
            }
        }

        return array_values($merged);
    }
}
