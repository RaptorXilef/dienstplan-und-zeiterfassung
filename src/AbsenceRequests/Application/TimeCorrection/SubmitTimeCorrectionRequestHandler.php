<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Application\TimeCorrection;

use App\AbsenceRequests\Application\AbsenceRequestsAccessDeniedException;
use App\AbsenceRequests\Application\AbsenceRequestsNotFoundException;
use App\AbsenceRequests\Application\AbsenceRequestsValidationException;
use App\AbsenceRequests\Application\Port\TimeCorrectionRequestRepositoryInterface;
use App\AbsenceRequests\Application\Security\AbsenceRequestsAccessPolicy;
use App\AbsenceRequests\Domain\WorkdayRangeExpander;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\TimeCorrectionRequestEntity;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Identity\FacilityNotificationRecipientLookupInterface;
use App\Contracts\Notifications\NotificationDispatcherInterface;
use App\Contracts\Notifications\NotificationDispatchItem;
use App\Contracts\Notifications\NotificationType;
use App\Contracts\Security\LeadApprovalPolicyInterface;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\IdGeneratorInterface;
use App\SharedKernel\Domain\TimeOfDay;
use App\SharedKernel\Domain\UserId;

final readonly class SubmitTimeCorrectionRequestHandler
{
    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private TimeCorrectionRequestRepositoryInterface $correctionRepository,
        private ClockInterface $clock,
        private IdGeneratorInterface $idGenerator,
        private AbsenceRequestsAccessPolicy $accessPolicy = new AbsenceRequestsAccessPolicy(),
        private ?LeadApprovalPolicyInterface $leadApprovalPolicy = null,
        private ?NotificationDispatcherInterface $notificationDispatcher = null,
        private ?FacilityNotificationRecipientLookupInterface $recipientLookup = null,
    ) {
    }

    public function handle(SubmitTimeCorrectionRequestCommand $command): TimeCorrectionRequestEntity
    {
        $facility = $this->facilityDirectory->findSummaryById($command->facilityId);
        if ($facility === null) {
            throw new AbsenceRequestsNotFoundException('Einrichtung wurde nicht gefunden.');
        }

        if (!$this->accessPolicy->canSubmitOwn($command->actor, $facility)) {
            throw new AbsenceRequestsAccessDeniedException('Keine Berechtigung zum Stellen eigener Arbeitszeitkorrektur-Antraege.');
        }

        if (!$facility->timeTrackingEnabled) {
            throw new AbsenceRequestsValidationException('Die Live-Stempeluhr ist fuer diese Einrichtung derzeit nicht aktiviert.');
        }

        $linkedStaffId = $command->actor->getLinkedStaffId();
        if ($linkedStaffId === null) {
            throw new AbsenceRequestsAccessDeniedException('Ihrem Benutzerkonto ist kein Mitarbeiterdatensatz zugeordnet.');
        }

        try {
            $workDate = WorkdayRangeExpander::parseIsoDate($command->workDateIso, 'Arbeitstag');
            $start = TimeOfDay::fromString(trim($command->proposedStartTime));
            $end = TimeOfDay::fromString(trim($command->proposedEndTime));

            $entity = new TimeCorrectionRequestEntity(
                id: $this->idGenerator->generateUuidV7(),
                facilityId: $command->facilityId,
                staffId: $linkedStaffId,
                requestedByUserId: $command->actor->getActorUserId(),
                workDate: $workDate,
                proposedStartHour: $start->hour,
                proposedStartMinute: $start->minute,
                proposedEndHour: $end->hour,
                proposedEndMinute: $end->minute,
                proposedBreakMinutes: $command->proposedBreakMinutes,
                reason: $command->reason,
                createdAt: $this->clock->now(),
                proposedEndsNextDay: $command->proposedEndsNextDay,
            );
        } catch (\InvalidArgumentException $exception) {
            throw new AbsenceRequestsValidationException($exception->getMessage(), previous: $exception);
        }

        $this->correctionRepository->save($entity);

        $requiresLeadApproval = $this->leadApprovalPolicy?->requiresLeadApprovalForStaff($facility->id, $linkedStaffId) ?? false;
        if ($requiresLeadApproval && $this->notificationDispatcher !== null) {
            $assignedApproverIds = $this->leadApprovalPolicy->assignedApproverUserIds($facility->id);
            $isEmergencyFallback = $assignedApproverIds === [];
            $recipientIds = $isEmergencyFallback
                ? $this->leadApprovalPolicy->emergencyFallbackAdminUserIds()
                : $this->mergeOptInAdmins($assignedApproverIds);
            $requesterUserId = $command->actor->getActorUserId();
            $dateLabel = $entity->getWorkDate()->format('d.m.Y');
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
                    type: $isEmergencyFallback ? NotificationType::LeadApprovalEmergencyFallback : NotificationType::TimeCorrectionRequested,
                    title: sprintf('Leitungs-Zeitkorrektur angefragt: %s (%s)', $command->actor->getDisplayName(), $dateLabel),
                    body: sprintf(
                        '%s (Einrichtungsleitung) beantragt eine Arbeitszeitkorrektur fuer %s (%s). Begruendung: %s%s',
                        $command->actor->getDisplayName(),
                        $dateLabel,
                        $entity->getProposedTimeRangeFormatted(),
                        $entity->getReason(),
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
