<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Application\SubmitAbsenceRequest;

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
use App\AbsenceRequests\Domain\AbsenceRequestType;
use App\AbsenceRequests\Domain\QuotaRuleDefinition;
use App\AbsenceRequests\Domain\WorkdayRangeExpander;
use App\AbsenceRequests\Domain\WorkdaySlot;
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
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\StaffSecondmentLookupInterface;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\IdGeneratorInterface;
use App\SharedKernel\Domain\ScheduleCodeEffect;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\TimeOfDay;
use App\SharedKernel\Domain\TimeRange;
use App\SharedKernel\Domain\UserId;
use App\ShiftPlanning\Domain\AbsenceCodeCatalog;
use App\ShiftPlanning\Domain\AnnualCounterType;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

final readonly class SubmitAbsenceRequestHandler
{
    public const string AUTO_APPROVE_DISPLAY_NAME = 'Automatisch (Einrichtungsregel)';

    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private AbsenceQuotaRuleRepositoryInterface $quotaRuleRepository,
        private AbsenceRequestRepositoryInterface $absenceRequestRepository,
        private WorkspaceAbsenceSupport $workspaceSupport,
        private ClockInterface $clock,
        private IdGeneratorInterface $idGenerator,
        private WorkdayRangeExpander $rangeExpander = new WorkdayRangeExpander(),
        private AbsenceQuotaEvaluator $quotaEvaluator = new AbsenceQuotaEvaluator(),
        private AbsenceRequestsAccessPolicy $accessPolicy = new AbsenceRequestsAccessPolicy(),
        private ?SickLeaveRecordRepositoryInterface $sickLeaveRepository = null,
        private ?LeadApprovalPolicyInterface $leadApprovalPolicy = null,
        private ?NotificationDispatcherInterface $notificationDispatcher = null,
        private ?FacilityNotificationRecipientLookupInterface $recipientLookup = null,
        private ?TimesheetSignatureChangeNotifierInterface $signatureChangeNotifier = null,
        private ?StaffSecondmentLookupInterface $secondmentLookup = null,
        private ?EntityManagerInterface $entityManager = null,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function handle(SubmitAbsenceRequestCommand $command): AbsenceRequestEntity
    {
        $facility = $this->facilityDirectory->findSummaryById($command->facilityId);
        if ($facility === null) {
            throw new AbsenceRequestsNotFoundException('Einrichtung wurde nicht gefunden.');
        }

        if (!$this->accessPolicy->canSubmitOwn($command->actor, $facility)) {
            throw new AbsenceRequestsAccessDeniedException('Keine Berechtigung zum Stellen eigener Abwesenheitsantraege.');
        }

        $linkedStaffId = $command->actor->getLinkedStaffId();
        if ($linkedStaffId === null) {
            throw new AbsenceRequestsAccessDeniedException('Ihrem Benutzerkonto ist kein Mitarbeiterdatensatz zugeordnet.');
        }

        if ($command->type === AbsenceRequestType::Azv && !$facility->effectiveAzvEnabled) {
            throw new AbsenceRequestsValidationException('AZV ist fuer diese Einrichtung aktuell deaktiviert und kann nicht neu beantragt werden.');
        }
        if ($command->type === AbsenceRequestType::Regenerationstag && !$facility->effectiveRtEnabled) {
            throw new AbsenceRequestsValidationException('Regenerationstage (RT) sind fuer diese Einrichtung aktuell deaktiviert und koennen nicht neu beantragt werden.');
        }
        if ($command->type === AbsenceRequestType::Bildungsurlaub && !$facility->effectiveBuEnabled) {
            throw new AbsenceRequestsValidationException('Bildungsurlaub (BU) ist fuer diese Einrichtung aktuell deaktiviert und kann nicht neu beantragt werden.');
        }

        try {
            $startDate = WorkdayRangeExpander::parseIsoDate($command->startDateIso, 'Startdatum');
            $endDate = WorkdayRangeExpander::parseIsoDate($command->endDateIso, 'Enddatum');
            $isoYears = $this->rangeExpander->resolveIsoYears($command->startDateIso, $command->endDateIso);
        } catch (\InvalidArgumentException $exception) {
            throw new AbsenceRequestsValidationException($exception->getMessage(), previous: $exception);
        }

        $startHour = null;
        $startMinute = null;
        $endHour = null;
        $endMinute = null;
        $hourlyRange = null;

        if ($command->type === AbsenceRequestType::OvertimeReductionHourly) {
            $hourlyRange = $this->parseHourlyRange($command->startTime, $command->endTime);
            $startHour = $hourlyRange->start->hour;
            $startMinute = $hourlyRange->start->minute;
            $endHour = $hourlyRange->end->hour;
            $endMinute = $hourlyRange->end->minute;
        }

        $now = $this->clock->now();

        $executeSubmission = function () use (
            $command,
            $facility,
            $linkedStaffId,
            $startDate,
            $endDate,
            $isoYears,
            $startHour,
            $startMinute,
            $endHour,
            $endMinute,
            $hourlyRange,
            $now,
        ): array {
            if ($this->entityManager !== null) {
                $connection = $this->entityManager->getConnection();
                if (!$connection->getDatabasePlatform() instanceof SQLitePlatform) {
                    $connection->fetchOne(
                        'SELECT id FROM facility WHERE id = :fid FOR UPDATE',
                        ['fid' => $command->facilityId->toString()],
                    );
                }
            }

            $snapshotsByYear = $this->workspaceSupport->loadSnapshotsForYears($command->facilityId, $isoYears);
            $noticesByYearWeek = WorkdayRangeExpander::extractFacilityDayNoticesByYearWeek($snapshotsByYear);

            $resolvedCustomCode = null;
            $resolvedCustomCodeLabel = null;
            if ($command->type === AbsenceRequestType::CustomCode) {
                $rawCustomCode = $command->customCode !== null ? trim($command->customCode) : '';
                if ($rawCustomCode === '') {
                    throw new AbsenceRequestsValidationException('Bitte waehlen Sie eine gueltige Code-Vorlage aus.');
                }
                $primarySnapshot = $snapshotsByYear[$facility->planningYear] ?? reset($snapshotsByYear) ?: null;
                $effectiveCatalog = $facility->effectiveScheduleCodeCatalog($primarySnapshot->scheduleCodeTemplates ?? []);
                $customDef = $effectiveCatalog->findRequestableCustomDefinition($rawCustomCode);
                if ($customDef === null) {
                    throw new AbsenceRequestsValidationException('Die gewaehlte Code-Vorlage ist fuer diese Einrichtung nicht als Antrag freigegeben.');
                }
                $resolvedCustomCode = $customDef->code;
                $resolvedCustomCodeLabel = $customDef->fullName;
            }

            try {
                $workdays = $this->rangeExpander->expand($command->startDateIso, $command->endDateIso, $noticesByYearWeek);
            } catch (\InvalidArgumentException $exception) {
                throw new AbsenceRequestsValidationException($exception->getMessage(), previous: $exception);
            }

            if ($workdays === []) {
                throw new AbsenceRequestsValidationException('Der gewaehlte Zeitraum enthaelt keine zu planenden Werktage (Mo-Fr ausserhalb von Feiertagen).');
            }

            if ($this->secondmentLookup !== null) {
                $outgoingSecondments = $this->secondmentLookup->findActiveForSourceFacilityInRange(
                    $facility->id,
                    $command->startDateIso,
                    $command->endDateIso,
                );
                $staffKey = $linkedStaffId->toString();
                foreach ($outgoingSecondments as $secondment) {
                    if ($secondment->staffId !== $staffKey) {
                        continue;
                    }
                    foreach ($workdays as $slot) {
                        if ($secondment->coversDate($slot->dateIso)) {
                            $dateGerman = WorkdayRangeExpander::parseIsoDate($slot->dateIso, 'Datum')->format('d.m.Y');
                            throw new AbsenceRequestsValidationException(sprintf('Am %s besteht eine aktive Abordnung in eine andere Einrichtung. Ein Abwesenheitsantrag in der Stamm-Einrichtung ist fuer diesen Zeitraum nicht moeglich.', $dateGerman));
                        }
                    }
                }
            }

            $this->assertNoSelfOverlap(
                facility: $facility,
                staffId: $linkedStaffId,
                startDate: $startDate,
                endDate: $endDate,
                requestedWorkdays: $workdays,
                snapshotsByYear: $snapshotsByYear,
                noticesByYearWeek: $noticesByYearWeek,
            );

            $staff = $this->workspaceSupport->findStaffMember($snapshotsByYear, $linkedStaffId);
            if ($staff === null) {
                $fallbackSnapshots = $this->workspaceSupport->loadSnapshotsForYears($command->facilityId, [$facility->planningYear]);
                $staff = $this->workspaceSupport->findStaffMember($fallbackSnapshots, $linkedStaffId);
            }

            $areaName = null;
            if ($staff?->areaId !== null) {
                foreach ($this->facilityDirectory->findAreasByFacilityId($command->facilityId) as $area) {
                    if ($area->id->equals($staff->areaId)) {
                        $areaName = $area->name;
                        break;
                    }
                }
            }

            $occupied = $this->workspaceSupport->collectOccupiedAbsences(
                facilityId: $command->facilityId,
                fromDateIso: $command->startDateIso,
                toDateIso: $command->endDateIso,
                snapshotsByYear: $snapshotsByYear,
                facilityDayNoticesByYearWeek: $noticesByYearWeek,
            );

            $ruleDefinitions = array_map(
                static fn (AbsenceQuotaRuleEntity $rule): QuotaRuleDefinition => $rule->toDefinition(),
                $this->quotaRuleRepository->findByFacility($command->facilityId),
            );

            $quotaResult = $this->quotaEvaluator->evaluate(
                requestedWorkdays: $workdays,
                requesterStaffId: $linkedStaffId,
                requesterAreaId: $staff?->areaId,
                requesterAreaName: $areaName,
                existingAbsences: $occupied,
                rules: $ruleDefinitions,
            );

            try {
                $entity = new AbsenceRequestEntity(
                    id: $this->idGenerator->generateUuidV7(),
                    facilityId: $command->facilityId,
                    staffId: $linkedStaffId,
                    requestedByUserId: $command->actor->getActorUserId(),
                    type: $command->type,
                    startDate: $startDate,
                    endDate: $endDate,
                    startHour: $startHour,
                    startMinute: $startMinute,
                    endHour: $endHour,
                    endMinute: $endMinute,
                    employeeNote: $command->employeeNote,
                    quotaExceededAtSubmission: $quotaResult->hasQuotaConflict,
                    quotaWarningSummary: $quotaResult->warningSummary,
                    createdAt: $now,
                    customCode: $resolvedCustomCode,
                    customCodeLabel: $resolvedCustomCodeLabel,
                );
            } catch (\InvalidArgumentException $exception) {
                throw new AbsenceRequestsValidationException($exception->getMessage(), previous: $exception);
            }

            $requiresLeadApproval = $this->leadApprovalPolicy?->requiresLeadApprovalForStaff($facility->id, $linkedStaffId) ?? false;

            // Optional facility auto-approval for hourly overtime reduction when no quota conflict exists
            // Disabled whenever the facility lead approval chain applies to this requester.
            if (
                !$requiresLeadApproval
                && $command->type === AbsenceRequestType::OvertimeReductionHourly
                && $facility->autoApproveHourlyOvertimeReduction
                && !$quotaResult->hasQuotaConflict
            ) {
                $entity->approve(
                    decidedByUserId: null,
                    decidedByDisplayName: self::AUTO_APPROVE_DISPLAY_NAME,
                    decidedAt: $now,
                );

                $this->workspaceSupport->applyWorkdaysToSnapshots(
                    snapshotsByYear: $snapshotsByYear,
                    staffId: $linkedStaffId,
                    workdays: $workdays,
                    type: $command->type,
                    hourlyWindow: $hourlyRange,
                );
            }

            $this->absenceRequestRepository->save($entity);

            return [$entity, $staff, $requiresLeadApproval];
        };

        if ($this->entityManager !== null) {
            $connection = $this->entityManager->getConnection();
            $connection->beginTransaction();

            try {
                /** @var array{0: AbsenceRequestEntity, 1: ?StaffMemberRecord, 2: bool} $committed */
                $committed = $executeSubmission();
                $this->entityManager->flush();
                $connection->commit();
            } catch (\Throwable $exception) {
                if ($connection->isTransactionActive()) {
                    $connection->rollBack();
                }

                throw $exception;
            }
        } else {
            /** @var array{0: AbsenceRequestEntity, 1: ?StaffMemberRecord, 2: bool} $committed */
            $committed = $executeSubmission();
        }

        [$entity, $staff, $requiresLeadApproval] = $committed;

        if ($entity->getStatus() === AbsenceRequestStatus::Approved && $this->signatureChangeNotifier !== null) {
            try {
                $cursor = $entity->getStartDate()->modify('first day of this month');
                $endMonth = $entity->getEndDate()->modify('first day of this month');
                while ($cursor <= $endMonth) {
                    $this->signatureChangeNotifier->notifyMonthDataChanged(
                        facilityId: $facility->id,
                        staffId: $entity->getStaffId(),
                        year: (int) $cursor->format('Y'),
                        month: (int) $cursor->format('n'),
                        source: 'absence_requests.absence_auto_approved',
                        actor: $command->actor,
                        metadata: [
                            'absence_request_id' => $entity->getId(),
                            'start_date' => $entity->getStartDateIso(),
                            'end_date' => $entity->getEndDateIso(),
                            'auto_approved' => true,
                        ],
                    );
                    $cursor = $cursor->modify('+1 month');
                }
            } catch (\Throwable $exception) {
                $this->logger?->error('Post-commit signature change notification failed after auto-approved absence: {message}', [
                    'requestId' => $entity->getId(),
                    'message' => $exception->getMessage(),
                ]);
            }
        }

        if ($requiresLeadApproval && $this->leadApprovalPolicy !== null && $this->notificationDispatcher !== null) {
            try {
                $assignedApproverIds = $this->leadApprovalPolicy->assignedApproverUserIds($facility->id);
                $isEmergencyFallback = $assignedApproverIds === [];
                $recipientIds = $isEmergencyFallback
                    ? $this->leadApprovalPolicy->emergencyFallbackAdminUserIds()
                    : $this->mergeOptInAdmins($assignedApproverIds);
                $requesterUserId = $command->actor->getActorUserId();
                $staffName = $staff->displayName ?? $command->actor->getDisplayName();
                $dateRange = $entity->getStartDateIso() === $entity->getEndDateIso()
                    ? $entity->getStartDate()->format('d.m.Y')
                    : sprintf('%s - %s', $entity->getStartDate()->format('d.m.Y'), $entity->getEndDate()->format('d.m.Y'));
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
                        type: $isEmergencyFallback ? NotificationType::LeadApprovalEmergencyFallback : NotificationType::AbsenceRequestSubmitted,
                        title: sprintf('Leitungs-Antrag eingegangen: %s (%s)', $staffName, $dateRange),
                        body: sprintf(
                            '%s (Einrichtungsleitung) hat einen Antrag (%s, %s) zur Freigabe eingereicht.%s',
                            $staffName,
                            $entity->getEffectiveLabel(),
                            $dateRange,
                            $fallbackSuffix,
                        ),
                        actionUrl: sprintf('/facilities/%s/requests?tab=approvals', $facility->id->toString()),
                    ));
                }
            } catch (\Throwable $exception) {
                $this->logger?->error('Post-commit notification dispatch failed after absence submission: {message}', [
                    'requestId' => $entity->getId(),
                    'message' => $exception->getMessage(),
                ]);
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

    private function parseHourlyRange(?string $rawStart, ?string $rawEnd): TimeRange
    {
        $trimmedStart = $rawStart !== null ? trim($rawStart) : '';
        $trimmedEnd = $rawEnd !== null ? trim($rawEnd) : '';

        if ($trimmedStart === '' || $trimmedEnd === '') {
            throw new AbsenceRequestsValidationException('Bitte geben Sie fuer stundenweisen Mehrzeitabbau sowohl Start- als auch Enduhrzeit (HH:MM) an.');
        }

        try {
            $range = new TimeRange(
                start: TimeOfDay::fromString($trimmedStart),
                end: TimeOfDay::fromString($trimmedEnd),
            );
        } catch (\InvalidArgumentException $exception) {
            throw new AbsenceRequestsValidationException('Ungueltige Uhrzeitangabe fuer den stundenweisen Mehrzeitabbau (Format HH:MM erwartet).', previous: $exception);
        }

        if (!$range->isValid()) {
            throw new AbsenceRequestsValidationException('Die Enduhrzeit muss nach der Startuhrzeit liegen.');
        }

        return $range;
    }

    /**
     * Strictly prevents duplicate non-sick absence requests when the requested range overlaps
     * an existing own pending/approved absence request, active sick leave, or direct schedule absence.
     *
     * @param list<WorkdaySlot>                          $requestedWorkdays
     * @param array<int, WorkspaceSnapshot>              $snapshotsByYear
     * @param array<int, array<int, array<int, string>>> $noticesByYearWeek
     */
    private function assertNoSelfOverlap(
        FacilitySummary $facility,
        StaffId $staffId,
        \DateTimeImmutable $startDate,
        \DateTimeImmutable $endDate,
        array $requestedWorkdays,
        array $snapshotsByYear,
        array $noticesByYearWeek,
    ): void {
        /** @var array<string, true> $requestedDates */
        $requestedDates = [];
        foreach ($requestedWorkdays as $slot) {
            $requestedDates[$slot->dateIso] = true;
        }

        $activeRequests = $this->absenceRequestRepository->findActiveOverlappingForStaff(
            facilityId: $facility->id,
            staffId: $staffId,
            fromDate: $startDate,
            toDate: $endDate,
        );

        foreach ($activeRequests as $existing) {
            $existingSlots = $this->rangeExpander->expand(
                $existing->getStartDateIso(),
                $existing->getEndDateIso(),
                $noticesByYearWeek,
            );
            foreach ($existingSlots as $slot) {
                if (!isset($requestedDates[$slot->dateIso])) {
                    continue;
                }

                $dateGerman = WorkdayRangeExpander::parseIsoDate($slot->dateIso, 'Datum')->format('d.m.Y');
                if ($existing->getStatus() === AbsenceRequestStatus::Pending) {
                    throw new AbsenceRequestsValidationException(sprintf('Fuer den gewaehlten Zeitraum besteht bereits ein offener Antrag (%s am %s). Bitte waehlen Sie freie Tage oder ziehen Sie den offenen Antrag zuerst zurueck.', $existing->getEffectiveLabel(), $dateGerman));
                }

                throw new AbsenceRequestsValidationException(sprintf('Fuer den gewaehlten Zeitraum besteht bereits eine genehmigte Abwesenheit (%s am %s). Bitte waehlen Sie freie Tage oder beantragen Sie zuerst eine Ruecknahme.', $existing->getEffectiveLabel(), $dateGerman));
            }
        }

        if ($this->sickLeaveRepository !== null) {
            $overlappingSickLeaves = $this->sickLeaveRepository->findOverlappingForStaff(
                facilityId: $facility->id,
                staffId: $staffId,
                fromDate: $startDate,
                toDate: $endDate,
            );

            foreach ($overlappingSickLeaves as $sick) {
                $sickSlots = $this->rangeExpander->expand(
                    $sick->getStartDateIso(),
                    $sick->getEndDateIso(),
                    $noticesByYearWeek,
                );
                foreach ($sickSlots as $slot) {
                    if (!isset($requestedDates[$slot->dateIso])) {
                        continue;
                    }

                    $dateGerman = WorkdayRangeExpander::parseIsoDate($slot->dateIso, 'Datum')->format('d.m.Y');
                    throw new AbsenceRequestsValidationException(sprintf('Fuer den gewaehlten Zeitraum liegt bereits eine Krankmeldung (%s am %s) vor. Ein weiterer Abwesenheitsantrag ist an diesen Tagen nicht moeglich.', $sick->getSickLeaveType()->label(), $dateGerman));
                }
            }
        }

        $staffKey = $staffId->toString();
        foreach ($requestedWorkdays as $slot) {
            $snapshot = $snapshotsByYear[$slot->isoYear] ?? null;
            if ($snapshot === null) {
                continue;
            }

            $dayNote = null;
            foreach ($snapshot->weeks as $week) {
                if ($week->weekNumber !== $slot->weekNumber) {
                    continue;
                }
                foreach ($week->employeeRows as $row) {
                    if ($row->staffId->toString() !== $staffKey) {
                        continue;
                    }
                    $dayNote = $row->days[$slot->dayOfWeek]->dayNote ?? null;
                    break;
                }
                break;
            }

            if ($dayNote === null || trim($dayNote) === '') {
                continue;
            }

            $effectiveScheduleCatalog = $facility->effectiveScheduleCodeCatalog($snapshot->scheduleCodeTemplates);
            $effectiveCatalog = AbsenceCodeCatalog::withScheduleCodeCatalog($effectiveScheduleCatalog);

            $dateGerman = WorkdayRangeExpander::parseIsoDate($slot->dateIso, 'Datum')->format('d.m.Y');
            if ($effectiveCatalog->isSickLeaveNote($dayNote)) {
                throw new AbsenceRequestsValidationException(sprintf('Fuer den gewaehlten Zeitraum liegt im Dienstplan bereits eine Krankmeldung (%s am %s) vor. Ein weiterer Abwesenheitsantrag ist an diesen Tagen nicht moeglich.', $effectiveCatalog->expandLabel($dayNote), $dateGerman));
            }

            $hasCustomBlockingCode = false;
            foreach ($effectiveCatalog->splitTokens($dayNote) as $token) {
                $customDef = $effectiveScheduleCatalog->matchCustomToken($token);
                if ($customDef !== null && !in_array($customDef->effect, [ScheduleCodeEffect::HintOnly, ScheduleCodeEffect::NoBreakOverride], true)) {
                    $hasCustomBlockingCode = true;
                    break;
                }
            }

            if (
                $this->quotaEvaluator->isQuotaRelevantScheduleNote($dayNote)
                || $effectiveCatalog->annualCounterType($dayNote) === AnnualCounterType::Bildungsurlaub
                || $hasCustomBlockingCode
            ) {
                throw new AbsenceRequestsValidationException(sprintf('Fuer den gewaehlten Zeitraum liegt im Dienstplan bereits eine Abwesenheit (%s am %s) vor. Bitte waehlen Sie freie Tage.', $effectiveCatalog->expandLabel($dayNote), $dateGerman));
            }
        }
    }
}
