<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Application\DecideAbsenceRequest;

use App\AbsenceRequests\Application\AbsenceRequestsAccessDeniedException;
use App\AbsenceRequests\Application\AbsenceRequestsNotFoundException;
use App\AbsenceRequests\Application\AbsenceRequestsValidationException;
use App\AbsenceRequests\Application\Port\AbsenceQuotaRuleRepositoryInterface;
use App\AbsenceRequests\Application\Port\AbsenceRequestRepositoryInterface;
use App\AbsenceRequests\Application\Port\SickLeaveRecordRepositoryInterface;
use App\AbsenceRequests\Application\Security\AbsenceRequestsAccessPolicy;
use App\AbsenceRequests\Application\Support\WorkspaceAbsenceSupport;
use App\AbsenceRequests\Domain\AbsenceQuotaEvaluator;
use App\AbsenceRequests\Domain\AbsenceRequestStatus;
use App\AbsenceRequests\Domain\QuotaRuleDefinition;
use App\AbsenceRequests\Domain\WorkdayRangeExpander;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\AbsenceQuotaRuleEntity;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\AbsenceRequestEntity;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilitySummary;
use App\Contracts\Identity\FacilityNotificationRecipientLookupInterface;
use App\Contracts\Notifications\NotificationDispatcherInterface;
use App\Contracts\Notifications\NotificationDispatchItem;
use App\Contracts\Notifications\NotificationType;
use App\Contracts\Reporting\TimesheetSignatureChangeNotifierInterface;
use App\Contracts\Security\LeadApprovalPolicyInterface;
use App\Contracts\Security\SecurityAuditRecorderInterface;
use App\Contracts\Security\UserRole;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;
use App\ShiftPlanning\Domain\AbsenceCodeCatalog;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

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
        private ?SickLeaveRecordRepositoryInterface $sickLeaveRepository = null,
        private AbsenceCodeCatalog $absenceCatalog = new AbsenceCodeCatalog(),
        private WorkdayRangeExpander $rangeExpander = new WorkdayRangeExpander(),
        private ?EntityManagerInterface $entityManager = null,
        private ?LoggerInterface $logger = null,
        private ?AbsenceQuotaRuleRepositoryInterface $quotaRuleRepository = null,
        private AbsenceQuotaEvaluator $quotaEvaluator = new AbsenceQuotaEvaluator(),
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

        $now = $this->clock->now();

        $executeDecision = function () use ($command, $facility, $now): array {
            $request = $this->absenceRequestRepository->findByIdForUpdate($command->requestId);
            if ($request === null || !$request->getFacilityId()->equals($command->facilityId)) {
                throw new AbsenceRequestsNotFoundException('Abwesenheitsantrag wurde nicht gefunden.');
            }

            $requiresLeadApproval = $this->leadApprovalPolicy?->requiresLeadApprovalForStaff($facility->id, $request->getStaffId()) ?? false;
            if (!$this->accessPolicy->canDecideAbsenceRequestForStaff($command->actor, $facility, $request->getStaffId())) {
                throw new AbsenceRequestsAccessDeniedException($requiresLeadApproval ? 'Antraege der Einrichtungsleitung duerfen bei aktiver Freigabepflicht ausschliesslich durch zugewiesene Freigeber entschieden werden.' : 'Keine Berechtigung zum Genehmigen oder Ablehnen von Antraegen.');
            }

            if (
                $command->actor->highestRole() === UserRole::Planer
                && $command->actor->getAllowedAreaIds() !== []
            ) {
                $isoYears = $this->rangeExpander->resolveIsoYears($request->getStartDateIso(), $request->getEndDateIso());
                $snapshotsByYear = $this->workspaceSupport->loadSnapshotsForYears($facility->id, $isoYears);
                $staff = $this->workspaceSupport->findStaffMember($snapshotsByYear, $request->getStaffId());
                if ($staff === null) {
                    $fallbackSnapshots = $this->workspaceSupport->loadSnapshotsForYears($facility->id, [$facility->planningYear]);
                    $staff = $this->workspaceSupport->findStaffMember($fallbackSnapshots, $request->getStaffId());
                }
                if (!$this->accessPolicy->isWithinPlanerAreaScope($command->actor, $staff?->areaId)) {
                    throw new AbsenceRequestsAccessDeniedException('Kein Zugriff auf Antraege ausserhalb der zugewiesenen Bereiche.');
                }
            }

            try {
                if ($command->decision === DecideAbsenceRequestCommand::DECISION_APPROVE) {
                    if ($request->getStatus() !== AbsenceRequestStatus::Pending) {
                        throw new AbsenceRequestsValidationException('Nur offene Antraege koennen genehmigt werden.');
                    }

                    $this->assertNoApprovalOverlaps($facility->id, $request);
                    $this->assertQuotaAllowsApproval($facility, $request, $command->confirmQuotaOverride);

                    $request->approve(
                        decidedByUserId: $command->actor->getActorUserId(),
                        decidedByDisplayName: $command->actor->getDisplayName(),
                        decidedAt: $now,
                        decisionReason: $command->decisionReason,
                    );
                    $this->workspaceSupport->applyRequestToWorkspace($request, $facility);
                } elseif ($command->decision === DecideAbsenceRequestCommand::DECISION_REJECT) {
                    if ($request->getStatus() !== AbsenceRequestStatus::Pending) {
                        throw new AbsenceRequestsValidationException('Nur offene Antraege koennen abgelehnt werden.');
                    }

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

            return [$request, $requiresLeadApproval];
        };

        if ($this->entityManager !== null) {
            $connection = $this->entityManager->getConnection();
            $connection->beginTransaction();

            try {
                /** @var array{0: AbsenceRequestEntity, 1: bool} $committed */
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
            /** @var array{0: AbsenceRequestEntity, 1: bool} $committed */
            $committed = $executeDecision();
        }

        [$request, $requiresLeadApproval] = $committed;

        $isApproved = $command->decision === DecideAbsenceRequestCommand::DECISION_APPROVE;
        if ($isApproved && $this->signatureChangeNotifier !== null) {
            try {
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
            } catch (\Throwable $exception) {
                $this->logger?->error('Post-commit signature change notification failed after absence decision: {message}', [
                    'requestId' => $request->getId(),
                    'message' => $exception->getMessage(),
                ]);
            }
        }
        if ($requiresLeadApproval && $this->auditRecorder !== null) {
            try {
                $this->auditRecorder->recordAuditEvent(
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
                        'emergency_fallback_active' => $this->leadApprovalPolicy?->isEmergencyFallbackActive($facility->id) ?? false,
                    ],
                );
            } catch (\Throwable $exception) {
                $this->logger?->error('Post-commit audit logging failed after absence decision: {message}', [
                    'requestId' => $request->getId(),
                    'message' => $exception->getMessage(),
                ]);
            }
        }

        if ($this->notificationDispatcher !== null) {
            try {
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
            } catch (\Throwable $exception) {
                $this->logger?->error('Post-commit notification dispatch failed after absence decision: {message}', [
                    'requestId' => $request->getId(),
                    'message' => $exception->getMessage(),
                ]);
            }
        }

        return $request;
    }

    private function assertNoApprovalOverlaps(FacilityId $facilityId, AbsenceRequestEntity $request): void
    {
        if ($this->sickLeaveRepository !== null) {
            $overlappingSickLeaves = $this->sickLeaveRepository->findOverlappingForStaff(
                facilityId: $facilityId,
                staffId: $request->getStaffId(),
                fromDate: $request->getStartDate(),
                toDate: $request->getEndDate(),
            );
            if ($overlappingSickLeaves !== []) {
                $firstSick = $overlappingSickLeaves[0];
                throw new AbsenceRequestsValidationException(sprintf('Genehmigung nicht moeglich: Im Zeitraum %s - %s liegt bereits eine aktive Krankmeldung vor.', $firstSick->getStartDate()->format('d.m.Y'), $firstSick->getEndDate()->format('d.m.Y')));
            }
        }

        $approvedOverlapping = $this->absenceRequestRepository->findApprovedOverlappingRange(
            facilityId: $facilityId,
            fromDate: $request->getStartDate(),
            toDate: $request->getEndDate(),
        );
        foreach ($approvedOverlapping as $existing) {
            if ($existing->getId() === $request->getId()) {
                continue;
            }
            if (!$existing->getStaffId()->equals($request->getStaffId())) {
                continue;
            }

            throw new AbsenceRequestsValidationException(sprintf('Genehmigung nicht moeglich: Es existiert bereits ein genehmigter Antrag (%s) fuer %s - %s.', $existing->getEffectiveLabel(), $existing->getStartDate()->format('d.m.Y'), $existing->getEndDate()->format('d.m.Y')));
        }

        $isoYears = $this->rangeExpander->resolveIsoYears($request->getStartDateIso(), $request->getEndDateIso());
        $snapshotsByYear = $this->workspaceSupport->loadSnapshotsForYears($facilityId, $isoYears);
        if ($snapshotsByYear === []) {
            return;
        }

        $notices = WorkdayRangeExpander::extractFacilityDayNoticesByYearWeek($snapshotsByYear);
        $workdays = $this->rangeExpander->expand($request->getStartDateIso(), $request->getEndDateIso(), $notices);
        $staffKey = $request->getStaffIdString();

        foreach ($workdays as $slot) {
            $snapshot = $snapshotsByYear[$slot->isoYear] ?? null;
            if ($snapshot === null) {
                continue;
            }

            foreach ($snapshot->weeks as $week) {
                if ($week->weekNumber !== $slot->weekNumber) {
                    continue;
                }

                foreach ($week->employeeRows as $row) {
                    if ($row->staffId->toString() !== $staffKey) {
                        continue;
                    }

                    $entry = $row->days[$slot->dayOfWeek] ?? null;
                    if ($entry !== null && $entry->dayNote !== null && $this->absenceCatalog->isSickLeaveNote($entry->dayNote)) {
                        $dateFormatted = WorkdayRangeExpander::parseIsoDate($slot->dateIso, 'Datum')->format('d.m.Y');
                        throw new AbsenceRequestsValidationException(sprintf('Genehmigung nicht moeglich: Am %s ist bereits eine Krankmeldung ("%s") im Dienstplan eingetragen.', $dateFormatted, $entry->dayNote));
                    }
                }
            }
        }
    }

    private function assertQuotaAllowsApproval(
        FacilitySummary $facility,
        AbsenceRequestEntity $request,
        bool $confirmQuotaOverride,
    ): void {
        if ($request->getType()->isHourly() || $this->quotaRuleRepository === null) {
            return;
        }

        $isoYears = $this->rangeExpander->resolveIsoYears($request->getStartDateIso(), $request->getEndDateIso());
        $snapshotsByYear = $this->workspaceSupport->loadSnapshotsForYears($facility->id, $isoYears);
        if ($snapshotsByYear === []) {
            return;
        }

        $noticesByYearWeek = WorkdayRangeExpander::extractFacilityDayNoticesByYearWeek($snapshotsByYear);
        $workdays = $this->rangeExpander->expand($request->getStartDateIso(), $request->getEndDateIso(), $noticesByYearWeek);
        if ($workdays === []) {
            return;
        }

        $staff = $this->workspaceSupport->findStaffMember($snapshotsByYear, $request->getStaffId());
        if ($staff === null) {
            $fallbackSnapshots = $this->workspaceSupport->loadSnapshotsForYears($facility->id, [$facility->planningYear]);
            $staff = $this->workspaceSupport->findStaffMember($fallbackSnapshots, $request->getStaffId());
        }

        $areaName = null;
        if ($staff?->areaId !== null) {
            foreach ($this->facilityDirectory->findAreasByFacilityId($facility->id) as $area) {
                if ($area->id->equals($staff->areaId)) {
                    $areaName = $area->name;
                    break;
                }
            }
        }

        $primarySnapshot = $snapshotsByYear[$facility->planningYear] ?? reset($snapshotsByYear);
        $effectiveScheduleCatalog = $facility->effectiveScheduleCodeCatalog($primarySnapshot->scheduleCodeTemplates);

        $occupied = $this->workspaceSupport->collectOccupiedAbsences(
            facilityId: $facility->id,
            fromDateIso: $request->getStartDateIso(),
            toDateIso: $request->getEndDateIso(),
            snapshotsByYear: $snapshotsByYear,
            facilityDayNoticesByYearWeek: $noticesByYearWeek,
            effectiveScheduleCodeCatalog: $effectiveScheduleCatalog,
        );

        $ruleDefinitions = array_map(
            static fn (AbsenceQuotaRuleEntity $rule): QuotaRuleDefinition => $rule->toDefinition(),
            $this->quotaRuleRepository->findByFacility($facility->id),
        );

        $quotaResult = $this->quotaEvaluator->evaluate(
            requestedWorkdays: $workdays,
            requesterStaffId: $request->getStaffId(),
            requesterAreaId: $staff?->areaId,
            requesterAreaName: $areaName,
            existingAbsences: $occupied,
            rules: $ruleDefinitions,
        );

        if ($quotaResult->hasQuotaConflict && !$confirmQuotaOverride) {
            $detail = $quotaResult->warningSummary ?? 'Kontingent-Limit ueberschritten.';
            throw new AbsenceRequestsValidationException(sprintf('Kontingent-Warnung: %s. Bitte bestaetigen Sie "Regel wirklich uebergehen und trotzdem bewilligen", um den Antrag dennoch zu genehmigen.', $detail));
        }
    }
}
