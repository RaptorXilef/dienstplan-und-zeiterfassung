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
use App\Contracts\Security\LeadApprovalPolicyInterface;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\UserId;

final readonly class RequestAbsenceCancellationHandler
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
    ) {
    }

    public function handle(RequestAbsenceCancellationCommand $command): AbsenceRequestEntity
    {
        $facility = $this->facilityDirectory->findSummaryById($command->facilityId);
        if ($facility === null) {
            throw new AbsenceRequestsNotFoundException('Einrichtung wurde nicht gefunden.');
        }

        if (!$this->accessPolicy->canSubmitOwn($command->actor, $facility)) {
            throw new AbsenceRequestsAccessDeniedException('Keine Berechtigung zum Beantragen einer Ruecknahme.');
        }

        $linkedStaffId = $command->actor->getLinkedStaffId();
        if ($linkedStaffId === null) {
            throw new AbsenceRequestsAccessDeniedException('Ihrem Benutzerkonto ist kein Mitarbeiterdatensatz zugeordnet.');
        }

        $request = $this->absenceRequestRepository->findById($command->requestId);
        if ($request === null || !$request->getFacilityId()->equals($command->facilityId)) {
            throw new AbsenceRequestsNotFoundException('Abwesenheitsantrag wurde nicht gefunden.');
        }

        if (!$request->getStaffId()->equals($linkedStaffId)) {
            throw new AbsenceRequestsAccessDeniedException('Sie koennen nur die Ruecknahme eigener genehmigter Abwesenheiten beantragen.');
        }

        try {
            $request->requestCancellation($this->clock->now(), $command->reason);
        } catch (\InvalidArgumentException $exception) {
            throw new AbsenceRequestsValidationException($exception->getMessage(), previous: $exception);
        }

        $this->absenceRequestRepository->save($request);

        if ($this->notificationDispatcher !== null) {
            $snapshots = $this->workspaceSupport->loadSnapshotsForYears(
                $command->facilityId,
                [$facility->planningYear, (int) $request->getStartDate()->format('Y')],
            );
            $staff = $this->workspaceSupport->findStaffMember($snapshots, $linkedStaffId);
            $staffName = $staff->displayName ?? $command->actor->getDisplayName();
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

            $actorUserId = $command->actor->getActorUserId();
            $dateRange = $request->getStartDateIso() === $request->getEndDateIso()
                ? $request->getStartDate()->format('d.m.Y')
                : sprintf('%s - %s', $request->getStartDate()->format('d.m.Y'), $request->getEndDate()->format('d.m.Y'));
            $reasonSuffix = $request->getCancellationReason() !== null
                ? sprintf(' Hinweis: %s', $request->getCancellationReason())
                : '';
            $fallbackSuffix = $isEmergencyFallback
                ? ' Hinweis: Aktuell ist kein aktiver Freigeber zugewiesen (Notfall-Fallback).'
                : '';

            foreach ($recipientIds as $recipientUserId) {
                if ($recipientUserId->equals($actorUserId)) {
                    continue;
                }

                $this->notificationDispatcher->dispatch(new NotificationDispatchItem(
                    recipientUserId: $recipientUserId,
                    facilityId: $facility->id,
                    type: $isEmergencyFallback ? NotificationType::LeadApprovalEmergencyFallback : NotificationType::AbsenceCancellationRequested,
                    title: sprintf('Ruecknahme beantragt: %s (%s)', $staffName, $dateRange),
                    body: sprintf(
                        '%s beantragt die Ruecknahme der genehmigten Abwesenheit (%s, %s).%s%s',
                        $staffName,
                        $request->getEffectiveLabel(),
                        $dateRange,
                        $reasonSuffix,
                        $fallbackSuffix,
                    ),
                    actionUrl: sprintf('/facilities/%s/requests?tab=approvals', $facility->id->toString()),
                ));
            }
        }

        return $request;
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
