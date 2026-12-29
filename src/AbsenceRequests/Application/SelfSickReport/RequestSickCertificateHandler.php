<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Application\SelfSickReport;

use App\AbsenceRequests\Application\AbsenceRequestsAccessDeniedException;
use App\AbsenceRequests\Application\AbsenceRequestsNotFoundException;
use App\AbsenceRequests\Application\AbsenceRequestsValidationException;
use App\AbsenceRequests\Application\Port\SickLeaveRecordRepositoryInterface;
use App\AbsenceRequests\Application\Security\AbsenceRequestsAccessPolicy;
use App\AbsenceRequests\Application\Support\WorkspaceAbsenceSupport;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\SickLeaveRecordEntity;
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

final readonly class RequestSickCertificateHandler
{
    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private SickLeaveRecordRepositoryInterface $sickLeaveRepository,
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

    public function handle(RequestSickCertificateCommand $command): SickLeaveRecordEntity
    {
        $facility = $this->facilityDirectory->findSummaryById($command->facilityId);
        if ($facility === null) {
            throw new AbsenceRequestsNotFoundException('Einrichtung wurde nicht gefunden.');
        }

        if (!$this->accessPolicy->canAccessApprovalsQueue($command->actor, $facility)) {
            throw new AbsenceRequestsAccessDeniedException('Keine Berechtigung zum Anfordern eines aerztlichen Attests.');
        }

        $executeDecision = function () use ($command, $facility): array {
            $record = $this->sickLeaveRepository->findByIdForUpdate($command->sickRecordId);
            if ($record === null || !$record->getFacilityId()->equals($command->facilityId)) {
                throw new AbsenceRequestsNotFoundException('Krankmeldung wurde nicht gefunden.');
            }

            $requiresLeadApproval = $this->leadApprovalPolicy?->requiresLeadApprovalForStaff($facility->id, $record->getStaffId()) ?? false;
            if (!$this->accessPolicy->canDecideAbsenceRequestForStaff($command->actor, $facility, $record->getStaffId())) {
                throw new AbsenceRequestsAccessDeniedException($requiresLeadApproval ? 'Attestanforderungen fuer die Einrichtungsleitung duerfen bei aktiver Freigabepflicht ausschliesslich durch zugewiesene Freigeber erfolgen.' : 'Keine Berechtigung zum Anfordern eines aerztlichen Attests.');
            }

            try {
                $record->requireCertificate(
                    requestedByUserId: $command->actor->getActorUserId(),
                    requestedByDisplayName: $command->actor->getDisplayName(),
                    requestedAt: $this->clock->now(),
                    note: $command->note,
                );
            } catch (\InvalidArgumentException $exception) {
                throw new AbsenceRequestsValidationException($exception->getMessage(), previous: $exception);
            }

            $convertedDays = $this->workspaceSupport->convertKarenzToCertificateInWorkspace($record);
            $this->sickLeaveRepository->save($record);

            return [$record, $requiresLeadApproval, $convertedDays];
        };

        if ($this->entityManager !== null) {
            $connection = $this->entityManager->getConnection();
            $connection->beginTransaction();

            try {
                /** @var array{0: SickLeaveRecordEntity, 1: bool, 2: int} $committed */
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
            /** @var array{0: SickLeaveRecordEntity, 1: bool, 2: int} $committed */
            $committed = $executeDecision();
        }

        [$record, $requiresLeadApproval, $convertedDays] = $committed;

        if ($convertedDays > 0 && $this->signatureChangeNotifier !== null) {
            try {
                /** @var array<string, array{0: int, 1: int}> $affectedMonths */
                $affectedMonths = [];
                $cursor = $record->getStartDate()->setTime(0, 0, 0);
                $end = $record->getEndDate()->setTime(0, 0, 0);
                while ($cursor <= $end) {
                    $y = (int) $cursor->format('Y');
                    $m = (int) $cursor->format('n');
                    $affectedMonths[sprintf('%04d-%02d', $y, $m)] = [$y, $m];
                    $cursor = $cursor->modify('+1 day');
                }
                foreach ($affectedMonths as [$affectedYear, $affectedMonth]) {
                    $this->signatureChangeNotifier->notifyMonthDataChanged(
                        facilityId: $facility->id,
                        staffId: $record->getStaffId(),
                        year: $affectedYear,
                        month: $affectedMonth,
                        source: 'absence_requests.request_sick_certificate',
                        actor: $command->actor,
                    );
                }
            } catch (\Throwable $exception) {
                $this->logger?->error('Post-commit signature change notification failed after sick certificate request: {message}', [
                    'sickRecordId' => $record->getId(),
                    'message' => $exception->getMessage(),
                ]);
            }
        }

        if ($requiresLeadApproval && $this->auditRecorder !== null) {
            try {
                $this->auditRecorder->recordAuditEvent(
                    actor: $command->actor,
                    action: 'lead_approval.request_approved',
                    targetType: 'sick_leave_record',
                    targetId: $record->getId(),
                    metadata: [
                        'facility_id' => $facility->id->toString(),
                        'request_type' => 'sick_certificate_request',
                        'request_id' => $record->getId(),
                        'requester_staff_id' => $record->getStaffIdString(),
                        'requester_user_id' => $record->getRecordedByUserId()->toString(),
                        'decision_reason' => $command->note,
                        'is_admin_override' => $command->actor->isSystemAdmin(),
                        'emergency_fallback_active' => $this->leadApprovalPolicy?->isEmergencyFallbackActive($facility->id) ?? false,
                    ],
                );
            } catch (\Throwable $exception) {
                $this->logger?->error('Post-commit audit logging failed after sick certificate request: {message}', [
                    'sickRecordId' => $record->getId(),
                    'message' => $exception->getMessage(),
                ]);
            }
        }

        if ($this->notificationDispatcher !== null) {
            try {
                $recipientUserId = $this->recipientLookup?->findUserIdForLinkedStaff($facility->id, $record->getStaffId());
                if ($recipientUserId !== null) {
                    $dateRange = $record->getStartDateIso() === $record->getEndDateIso()
                        ? $record->getStartDate()->format('d.m.Y')
                        : sprintf('%s - %s', $record->getStartDate()->format('d.m.Y'), $record->getEndDate()->format('d.m.Y'));
                    $trimmedNote = $record->getCertificateRequestNote();
                    $noteSuffix = $trimmedNote !== null ? sprintf(' Hinweis: %s', $trimmedNote) : '';

                    $this->notificationDispatcher->dispatch(new NotificationDispatchItem(
                        recipientUserId: $recipientUserId,
                        facilityId: $facility->id,
                        type: NotificationType::SickCertificateRequested,
                        title: sprintf('Aerztliches Attest (AU) angefordert (%s)', $dateRange),
                        body: sprintf(
                            '%s bittet fuer Ihre Krankmeldung vom %s um ein aerztliches Attest (AU). Der Eintrag wurde im Dienstplan von KO auf KA (Krank mit Attest) umgestellt; Ihr Karenztag-Kontingent wurde wieder freigegeben.%s',
                            $command->actor->getDisplayName(),
                            $dateRange,
                            $noteSuffix,
                        ),
                        actionUrl: sprintf('/facilities/%s/requests', $facility->id->toString()),
                    ));
                }
            } catch (\Throwable $exception) {
                $this->logger?->error('Post-commit notification dispatch failed after sick certificate request: {message}', [
                    'sickRecordId' => $record->getId(),
                    'message' => $exception->getMessage(),
                ]);
            }
        }

        return $record;
    }
}
