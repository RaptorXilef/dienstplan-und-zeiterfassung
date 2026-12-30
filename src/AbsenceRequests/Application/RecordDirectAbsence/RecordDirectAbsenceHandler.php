<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Application\RecordDirectAbsence;

use App\AbsenceRequests\Application\AbsenceRequestsAccessDeniedException;
use App\AbsenceRequests\Application\AbsenceRequestsNotFoundException;
use App\AbsenceRequests\Application\AbsenceRequestsValidationException;
use App\AbsenceRequests\Application\Port\AbsenceQuotaRuleRepositoryInterface;
use App\AbsenceRequests\Application\Port\AbsenceRequestRepositoryInterface;
use App\AbsenceRequests\Application\Port\SickLeaveRecordRepositoryInterface;
use App\AbsenceRequests\Application\Security\AbsenceRequestsAccessPolicy;
use App\AbsenceRequests\Application\Support\WorkspaceAbsenceSupport;
use App\AbsenceRequests\Domain\AbsenceEmployeeConfirmationStatus;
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
use App\Contracts\Security\SecurityAuditRecorderInterface;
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

final readonly class RecordDirectAbsenceHandler
{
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
        private ?SecurityAuditRecorderInterface $auditRecorder = null,
        private ?NotificationDispatcherInterface $notificationDispatcher = null,
        private ?FacilityNotificationRecipientLookupInterface $recipientLookup = null,
        private ?TimesheetSignatureChangeNotifierInterface $signatureChangeNotifier = null,
        private ?StaffSecondmentLookupInterface $secondmentLookup = null,
        private ?EntityManagerInterface $entityManager = null,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function handle(RecordDirectAbsenceCommand $command): AbsenceRequestEntity
    {
        $facility = $this->facilityDirectory->findSummaryById($command->facilityId);
        if ($facility === null) {
            throw new AbsenceRequestsNotFoundException('Einrichtung wurde nicht gefunden.');
        }

        if (!$this->accessPolicy->canManageRequests($command->actor, $facility)) {
            throw new AbsenceRequestsAccessDeniedException('Keine Berechtigung zum direkten Eintragen von Abwesenheiten.');
        }

        if ($command->type === AbsenceRequestType::Azv && !$facility->effectiveAzvEnabled) {
            throw new AbsenceRequestsValidationException('AZV ist fuer diese Einrichtung aktuell deaktiviert.');
        }
        if ($command->type === AbsenceRequestType::Regenerationstag && !$facility->effectiveRtEnabled) {
            throw new AbsenceRequestsValidationException('Regenerationstage (RT) sind fuer diese Einrichtung aktuell deaktiviert.');
        }
        if ($command->type === AbsenceRequestType::Bildungsurlaub && !$facility->effectiveBuEnabled) {
            throw new AbsenceRequestsValidationException('Bildungsurlaub (BU) ist fuer diese Einrichtung aktuell deaktiviert.');
        }

        $trimmedNote = $command->note !== null ? trim($command->note) : '';
        if (mb_strlen($trimmedNote) > 500) {
            throw new AbsenceRequestsValidationException('Die Leitungsnotiz darf maximal 500 Zeichen enthalten.');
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

        $executeRecord = function () use (
            $command,
            $facility,
            $startDate,
            $endDate,
            $isoYears,
            $startHour,
            $startMinute,
            $endHour,
            $endMinute,
            $hourlyRange,
            $trimmedNote,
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
            if ($snapshotsByYear === []) {
                throw new AbsenceRequestsValidationException('Fuer das betroffene Planungsjahr ist derzeit kein Arbeitsbereich geladen.');
            }

            $staff = $this->workspaceSupport->findStaffMember($snapshotsByYear, $command->staffId);
            if ($staff === null) {
                $fallbackSnapshots = $this->workspaceSupport->loadSnapshotsForYears($command->facilityId, [$facility->planningYear]);
                $staff = $this->workspaceSupport->findStaffMember($fallbackSnapshots, $command->staffId);
            }
            if ($staff === null || !$staff->isActive) {
                throw new AbsenceRequestsNotFoundException('Aktiver Mitarbeiterdatensatz wurde im Arbeitsbereich nicht gefunden.');
            }

            $requiresLeadApproval = $this->leadApprovalPolicy?->requiresLeadApprovalForStaff($facility->id, $command->staffId) ?? false;
            if (!$this->accessPolicy->canRecordDirectAbsenceForStaff($command->actor, $facility, $staff->areaId, $command->staffId)) {
                throw new AbsenceRequestsAccessDeniedException($requiresLeadApproval ? 'Abwesenheiten der Einrichtungsleitung duerfen bei aktiver Freigabepflicht ausschliesslich durch zugewiesene Freigeber eingetragen werden.' : 'Keine Berechtigung zum Eintragen von Abwesenheiten fuer Mitarbeitende ausserhalb des zugewiesenen Bereichs.');
            }

            $noticesByYearWeek = WorkdayRangeExpander::extractFacilityDayNoticesByYearWeek($snapshotsByYear);

            $resolvedCustomCode = null;
            $resolvedCustomCodeLabel = null;
            if ($command->type === AbsenceRequestType::CustomCode) {
                $rawCustomCode = $command->customCode !== null ? trim($command->customCode) : '';
                if ($rawCustomCode === '') {
                    throw new AbsenceRequestsValidationException('Bitte waehlen Sie eine gueltige Code-Vorlage aus.');
                }
                $primarySnapshot = $snapshotsByYear[$facility->planningYear] ?? reset($snapshotsByYear);
                $effectiveCatalog = $facility->effectiveScheduleCodeCatalog($primarySnapshot->scheduleCodeTemplates);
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
                $staffKey = $command->staffId->toString();
                foreach ($outgoingSecondments as $secondment) {
                    if ($secondment->staffId !== $staffKey) {
                        continue;
                    }
                    foreach ($workdays as $slot) {
                        if ($secondment->coversDate($slot->dateIso)) {
                            $dateGerman = WorkdayRangeExpander::parseIsoDate($slot->dateIso, 'Datum')->format('d.m.Y');
                            throw new AbsenceRequestsValidationException(sprintf('Am %s besteht eine aktive Abordnung in eine andere Einrichtung. Eine Direkteintragung in der Stamm-Einrichtung ist fuer diesen Zeitraum nicht moeglich.', $dateGerman));
                        }
                    }
                }
            }

            $this->assertNoOverlaps(
                facility: $facility,
                staffId: $command->staffId,
                startDate: $startDate,
                endDate: $endDate,
                requestedWorkdays: $workdays,
                snapshotsByYear: $snapshotsByYear,
                noticesByYearWeek: $noticesByYearWeek,
            );

            $areaName = null;
            if ($staff->areaId !== null) {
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
                requesterStaffId: $command->staffId,
                requesterAreaId: $staff->areaId,
                requesterAreaName: $areaName,
                existingAbsences: $occupied,
                rules: $ruleDefinitions,
            );

            if ($quotaResult->hasQuotaConflict && !$command->confirmQuotaOverride) {
                $detail = $quotaResult->warningSummary ?? 'Kontingent-Limit ueberschritten.';
                throw new AbsenceRequestsValidationException(sprintf('Kontingent-Warnung: %s. Bitte bestaetigen Sie "Kontingent-Ueberschreitung bewusst uebergehen", um den Eintrag dennoch direkt vorzunehmen.', $detail));
            }

            $linkedUserId = $this->recipientLookup?->findUserIdForLinkedStaff($facility->id, $command->staffId);
            $requiresEmployeeConfirmation = $linkedUserId !== null
                && !$linkedUserId->equals($command->actor->getActorUserId());
            $confirmationStatus = $requiresEmployeeConfirmation
                ? AbsenceEmployeeConfirmationStatus::Pending
                : AbsenceEmployeeConfirmationStatus::NotRequired;

            try {
                $entity = new AbsenceRequestEntity(
                    id: $this->idGenerator->generateUuidV7(),
                    facilityId: $command->facilityId,
                    staffId: $command->staffId,
                    requestedByUserId: $command->actor->getActorUserId(),
                    type: $command->type,
                    startDate: $startDate,
                    endDate: $endDate,
                    startHour: $startHour,
                    startMinute: $startMinute,
                    endHour: $endHour,
                    endMinute: $endMinute,
                    employeeNote: null,
                    quotaExceededAtSubmission: $quotaResult->hasQuotaConflict,
                    quotaWarningSummary: $quotaResult->warningSummary,
                    createdAt: $now,
                    customCode: $resolvedCustomCode,
                    customCodeLabel: $resolvedCustomCodeLabel,
                );
            } catch (\InvalidArgumentException $exception) {
                throw new AbsenceRequestsValidationException($exception->getMessage(), previous: $exception);
            }

            $entity->markRecordedByManagement(
                actorUserId: $command->actor->getActorUserId(),
                actorDisplayName: $command->actor->getDisplayName(),
                recordedAt: $now,
                confirmationStatus: $confirmationStatus,
                decisionReason: $trimmedNote !== '' ? $trimmedNote : null,
            );

            $this->workspaceSupport->applyWorkdaysToSnapshots(
                snapshotsByYear: $snapshotsByYear,
                staffId: $command->staffId,
                workdays: $workdays,
                type: $command->type,
                hourlyWindow: $hourlyRange,
                customCode: $resolvedCustomCode,
                facility: $facility,
            );

            $this->absenceRequestRepository->save($entity);

            return [$entity, $staff, $workdays, $linkedUserId, $requiresEmployeeConfirmation, $requiresLeadApproval];
        };

        if ($this->entityManager !== null) {
            $connection = $this->entityManager->getConnection();
            $connection->beginTransaction();

            try {
                /** @var array{0: AbsenceRequestEntity, 1: StaffMemberRecord, 2: non-empty-list<WorkdaySlot>, 3: ?UserId, 4: bool, 5: bool} $committed */
                $committed = $executeRecord();
                $this->entityManager->flush();
                $connection->commit();
            } catch (\Throwable $exception) {
                if ($connection->isTransactionActive()) {
                    $connection->rollBack();
                }

                throw $exception;
            }
        } else {
            /** @var array{0: AbsenceRequestEntity, 1: StaffMemberRecord, 2: non-empty-list<WorkdaySlot>, 3: ?UserId, 4: bool, 5: bool} $committed */
            $committed = $executeRecord();
        }

        [$entity, $staff, $workdays, $linkedUserId, $requiresEmployeeConfirmation, $requiresLeadApproval] = $committed;

        if ($this->signatureChangeNotifier !== null) {
            try {
                /** @var array<string, array{0: int, 1: int}> $affectedMonths */
                $affectedMonths = [];
                foreach ($workdays as $slot) {
                    $y = (int) substr($slot->dateIso, 0, 4);
                    $m = (int) substr($slot->dateIso, 5, 2);
                    $affectedMonths[sprintf('%04d-%02d', $y, $m)] = [$y, $m];
                }

                foreach ($affectedMonths as [$affectedYear, $affectedMonth]) {
                    $this->signatureChangeNotifier->notifyMonthDataChanged(
                        facilityId: $facility->id,
                        staffId: $entity->getStaffId(),
                        year: $affectedYear,
                        month: $affectedMonth,
                        source: 'absence_requests.direct_record',
                        actor: $command->actor,
                        metadata: [
                            'absence_request_id' => $entity->getId(),
                            'start_date' => $entity->getStartDateIso(),
                            'end_date' => $entity->getEndDateIso(),
                            'recorded_by_management' => true,
                        ],
                    );
                }
            } catch (\Throwable $exception) {
                $this->logger?->error('Post-commit signature change notification failed after direct absence recording: {message}', [
                    'requestId' => $entity->getId(),
                    'message' => $exception->getMessage(),
                ]);
            }
        }

        if ($requiresLeadApproval && $this->auditRecorder !== null) {
            try {
                $this->auditRecorder->recordAuditEvent(
                    actor: $command->actor,
                    action: 'lead_approval.direct_absence_recorded',
                    targetType: 'absence_request',
                    targetId: $entity->getId(),
                    metadata: [
                        'facility_id' => $facility->id->toString(),
                        'request_id' => $entity->getId(),
                        'staff_id' => $entity->getStaffIdString(),
                        'start_date' => $entity->getStartDateIso(),
                        'end_date' => $entity->getEndDateIso(),
                    ],
                );
            } catch (\Throwable $exception) {
                $this->logger?->error('Post-commit audit logging failed after direct absence recording: {message}', [
                    'requestId' => $entity->getId(),
                    'message' => $exception->getMessage(),
                ]);
            }
        }

        if ($requiresEmployeeConfirmation && $linkedUserId !== null && $this->notificationDispatcher !== null) {
            try {
                $dateRange = $entity->getStartDateIso() === $entity->getEndDateIso()
                    ? $entity->getStartDate()->format('d.m.Y')
                    : sprintf('%s - %s', $entity->getStartDate()->format('d.m.Y'), $entity->getEndDate()->format('d.m.Y'));

                $this->notificationDispatcher->dispatch(new NotificationDispatchItem(
                    recipientUserId: $linkedUserId,
                    facilityId: $facility->id,
                    type: NotificationType::AbsenceRecordedConfirmationRequired,
                    title: sprintf('Abwesenheit eingetragen: %s (%s)', $entity->getEffectiveLabel(), $dateRange),
                    body: sprintf(
                        '%s hat fuer %s eine Abwesenheit (%s, %s) direkt im Dienstplan eingetragen. Bitte bestaetigen Sie den Eintrag im Vier-Augen-Prinzip oder stellen Sie eine Rueckfrage.',
                        $command->actor->getDisplayName(),
                        $staff->displayName,
                        $entity->getEffectiveLabel(),
                        $dateRange,
                    ),
                    actionUrl: sprintf('/facilities/%s/requests?tab=requests#ar-confirm-card', $facility->id->toString()),
                ));
            } catch (\Throwable $exception) {
                $this->logger?->error('Post-commit notification dispatch failed after direct absence recording: {message}', [
                    'requestId' => $entity->getId(),
                    'message' => $exception->getMessage(),
                ]);
            }
        }

        return $entity;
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
     * @param list<WorkdaySlot>                          $requestedWorkdays
     * @param array<int, WorkspaceSnapshot>              $snapshotsByYear
     * @param array<int, array<int, array<int, string>>> $noticesByYearWeek
     */
    private function assertNoOverlaps(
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
                    throw new AbsenceRequestsValidationException(sprintf('Fuer den gewaehlten Zeitraum besteht bereits ein offener Antrag (%s am %s). Bitte entscheiden Sie zuerst den offenen Antrag.', $existing->getEffectiveLabel(), $dateGerman));
                }

                throw new AbsenceRequestsValidationException(sprintf('Fuer den gewaehlten Zeitraum besteht bereits eine genehmigte Abwesenheit (%s am %s).', $existing->getEffectiveLabel(), $dateGerman));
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
                    throw new AbsenceRequestsValidationException(sprintf('Fuer den gewaehlten Zeitraum liegt bereits eine Krankmeldung (%s am %s) vor.', $sick->getSickLeaveType()->label(), $dateGerman));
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
                throw new AbsenceRequestsValidationException(sprintf('Fuer den gewaehlten Zeitraum liegt im Dienstplan bereits eine Krankmeldung (%s am %s) vor.', $effectiveCatalog->expandLabel($dayNote), $dateGerman));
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
                throw new AbsenceRequestsValidationException(sprintf('Fuer den gewaehlten Zeitraum liegt im Dienstplan bereits eine Abwesenheit (%s am %s) vor.', $effectiveCatalog->expandLabel($dayNote), $dateGerman));
            }
        }
    }
}
