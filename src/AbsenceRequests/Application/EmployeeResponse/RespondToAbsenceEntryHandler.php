<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Application\EmployeeResponse;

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
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\UserId;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

final readonly class RespondToAbsenceEntryHandler
{
    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private AbsenceRequestRepositoryInterface $absenceRequestRepository,
        private ClockInterface $clock,
        private AbsenceRequestsAccessPolicy $accessPolicy = new AbsenceRequestsAccessPolicy(),
        private ?WorkspaceAbsenceSupport $workspaceSupport = null,
        private ?NotificationDispatcherInterface $notificationDispatcher = null,
        private ?FacilityNotificationRecipientLookupInterface $recipientLookup = null,
        private ?EntityManagerInterface $entityManager = null,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function handle(RespondToAbsenceEntryCommand $command): AbsenceRequestEntity
    {
        $facility = $this->facilityDirectory->findSummaryById($command->facilityId);
        if ($facility === null) {
            throw new AbsenceRequestsNotFoundException('Einrichtung wurde nicht gefunden.');
        }

        $now = $this->clock->now();

        $executeResponse = function () use ($command, $facility, $now): AbsenceRequestEntity {
            $request = $this->absenceRequestRepository->findByIdForUpdate($command->requestId);
            if ($request === null || !$request->getFacilityId()->equals($command->facilityId)) {
                throw new AbsenceRequestsNotFoundException('Abwesenheitseintrag wurde nicht gefunden.');
            }

            if (!$this->accessPolicy->canRespondToAbsenceRequest($command->actor, $facility, $request)) {
                throw new AbsenceRequestsAccessDeniedException('Nur die betroffene Person selbst darf direkt eingetragene Abwesenheiten bestaetigen oder eine Rueckfrage stellen (Vier-Augen-Prinzip).');
            }

            if (!$request->isRecordedByManagement()) {
                throw new AbsenceRequestsValidationException('Dieser Eintrag wurde nicht direkt von der Leitung erfasst und erfordert keine Vier-Augen-Bestaetigung.');
            }

            if ($request->getStatus() !== AbsenceRequestStatus::Approved) {
                throw new AbsenceRequestsValidationException('Fuer diesen Abwesenheitseintrag ist keine Bestaetigung mehr moeglich.');
            }

            if (!$request->getEmployeeConfirmationStatus()->requiresAction()) {
                throw new AbsenceRequestsValidationException('Fuer diese Abwesenheit liegt keine offene Bestaetigungsanfrage vor.');
            }

            try {
                if ($command->decision === RespondToAbsenceEntryCommand::DECISION_CONFIRM) {
                    $request->confirmByEmployee($now);
                } elseif ($command->decision === RespondToAbsenceEntryCommand::DECISION_DISPUTE) {
                    $request->disputeByEmployee($command->note, $now);
                } else {
                    throw new AbsenceRequestsValidationException('Ungueltige Rueckmeldungsaktion.');
                }
            } catch (\InvalidArgumentException $exception) {
                throw new AbsenceRequestsValidationException($exception->getMessage(), previous: $exception);
            }

            $this->absenceRequestRepository->save($request);

            return $request;
        };

        if ($this->entityManager !== null) {
            $connection = $this->entityManager->getConnection();
            $connection->beginTransaction();

            try {
                $request = $executeResponse();
                $this->entityManager->flush();
                $connection->commit();
            } catch (\Throwable $exception) {
                if ($connection->isTransactionActive()) {
                    $connection->rollBack();
                }

                throw $exception;
            }
        } else {
            $request = $executeResponse();
        }

        if ($this->notificationDispatcher !== null) {
            try {
                $dateRange = $request->getStartDateIso() === $request->getEndDateIso()
                    ? $request->getStartDate()->format('d.m.Y')
                    : sprintf('%s - %s', $request->getStartDate()->format('d.m.Y'), $request->getEndDate()->format('d.m.Y'));

                $actorUserId = $command->actor->getActorUserId();
                $actorName = $command->actor->getDisplayName();

                if ($command->decision === RespondToAbsenceEntryCommand::DECISION_DISPUTE) {
                    $staffAreaId = null;
                    if ($this->workspaceSupport !== null) {
                        $snapshots = $this->workspaceSupport->loadSnapshotsForYears($facility->id, [$facility->planningYear]);
                        $staff = $this->workspaceSupport->findStaffMember($snapshots, $request->getStaffId());
                        $staffAreaId = $staff?->areaId;
                    }

                    /** @var array<string, UserId> $recipients */
                    $recipients = [];
                    $decidedBy = $request->getDecidedByUserId();
                    if ($decidedBy !== null) {
                        $recipients[$decidedBy->toString()] = $decidedBy;
                    }
                    if ($this->recipientLookup !== null) {
                        foreach ($this->recipientLookup->findPlannerAndLeitungUserIds($facility->id, $staffAreaId) as $leadId) {
                            $recipients[$leadId->toString()] = $leadId;
                        }
                    }

                    foreach ($recipients as $recipientId) {
                        if ($recipientId->equals($actorUserId)) {
                            continue;
                        }

                        $this->notificationDispatcher->dispatch(new NotificationDispatchItem(
                            recipientUserId: $recipientId,
                            facilityId: $facility->id,
                            type: NotificationType::AbsenceRecordedDisputed,
                            title: sprintf('Rueckfrage zu eingetragener Abwesenheit: %s (%s)', $actorName, $dateRange),
                            body: sprintf(
                                '%s hat eine Rueckfrage zu der direkt eingetragenen Abwesenheit (%s, %s) gestellt. Bitte pruefen Sie die Details in den Genehmigungen.',
                                $actorName,
                                $request->getEffectiveLabel(),
                                $dateRange,
                            ),
                            actionUrl: sprintf('/facilities/%s/requests?tab=approvals#ar-disputed-entries', $facility->id->toString()),
                        ));
                    }
                } elseif ($command->decision === RespondToAbsenceEntryCommand::DECISION_CONFIRM) {
                    $decidedBy = $request->getDecidedByUserId();
                    if ($decidedBy !== null && !$decidedBy->equals($actorUserId)) {
                        $this->notificationDispatcher->dispatch(new NotificationDispatchItem(
                            recipientUserId: $decidedBy,
                            facilityId: $facility->id,
                            type: NotificationType::AbsenceRecordedConfirmed,
                            title: sprintf('Abwesenheit bestaetigt: %s (%s)', $actorName, $dateRange),
                            body: sprintf(
                                '%s hat die direkt eingetragene Abwesenheit (%s, %s) im Vier-Augen-Prinzip bestaetigt.',
                                $actorName,
                                $request->getEffectiveLabel(),
                                $dateRange,
                            ),
                            actionUrl: sprintf('/facilities/%s/requests?tab=approvals', $facility->id->toString()),
                        ));
                    }
                }
            } catch (\Throwable $exception) {
                $this->logger?->error('Post-commit notification dispatch failed after employee absence response: {message}', [
                    'requestId' => $request->getId(),
                    'message' => $exception->getMessage(),
                ]);
            }
        }

        return $request;
    }
}
