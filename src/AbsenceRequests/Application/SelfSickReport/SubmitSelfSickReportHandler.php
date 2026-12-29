<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Application\SelfSickReport;

use App\AbsenceRequests\Application\AbsenceRequestsAccessDeniedException;
use App\AbsenceRequests\Application\AbsenceRequestsNotFoundException;
use App\AbsenceRequests\Application\AbsenceRequestsValidationException;
use App\AbsenceRequests\Application\Port\SickLeaveRecordRepositoryInterface;
use App\AbsenceRequests\Application\RecordSickLeave\RecordSickLeaveResult;
use App\AbsenceRequests\Application\Security\AbsenceRequestsAccessPolicy;
use App\AbsenceRequests\Application\Support\SickLeaveAbsenceOverrideService;
use App\AbsenceRequests\Application\Support\WorkspaceAbsenceSupport;
use App\AbsenceRequests\Domain\AbsenceScheduleApplier;
use App\AbsenceRequests\Domain\SickLeaveType;
use App\AbsenceRequests\Domain\WorkdayRangeExpander;
use App\AbsenceRequests\Domain\WorkdaySlot;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\SickLeaveRecordEntity;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Identity\FacilityNotificationRecipientLookupInterface;
use App\Contracts\Notifications\NotificationDispatcherInterface;
use App\Contracts\Notifications\NotificationDispatchItem;
use App\Contracts\Notifications\NotificationType;
use App\Contracts\Reporting\TimesheetSignatureChangeNotifierInterface;
use App\Contracts\Security\LeadApprovalPolicyInterface;
use App\Contracts\Workspace\StaffMemberRecord;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\IdGeneratorInterface;
use App\ShiftPlanning\Domain\AbsenceCodeCatalog;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

final readonly class SubmitSelfSickReportHandler
{
    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private SickLeaveRecordRepositoryInterface $sickLeaveRepository,
        private WorkspaceAbsenceSupport $workspaceSupport,
        private ClockInterface $clock,
        private IdGeneratorInterface $idGenerator,
        private WorkdayRangeExpander $rangeExpander = new WorkdayRangeExpander(),
        private AbsenceScheduleApplier $scheduleApplier = new AbsenceScheduleApplier(),
        private AbsenceRequestsAccessPolicy $accessPolicy = new AbsenceRequestsAccessPolicy(),
        private ?NotificationDispatcherInterface $notificationDispatcher = null,
        private ?FacilityNotificationRecipientLookupInterface $recipientLookup = null,
        private ?SickLeaveAbsenceOverrideService $absenceOverrideService = null,
        private ?LeadApprovalPolicyInterface $leadApprovalPolicy = null,
        private ?TimesheetSignatureChangeNotifierInterface $signatureChangeNotifier = null,
        private ?EntityManagerInterface $entityManager = null,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function handle(SubmitSelfSickReportCommand $command): RecordSickLeaveResult
    {
        $facility = $this->facilityDirectory->findSummaryById($command->facilityId);
        if ($facility === null) {
            throw new AbsenceRequestsNotFoundException('Einrichtung wurde nicht gefunden.');
        }

        if (!$this->accessPolicy->canSubmitOwn($command->actor, $facility)) {
            throw new AbsenceRequestsAccessDeniedException('Keine Berechtigung zum Einreichen einer eigenen Krankmeldung.');
        }

        $linkedStaffId = $command->actor->getLinkedStaffId();
        if ($linkedStaffId === null) {
            throw new AbsenceRequestsAccessDeniedException('Ihrem Benutzerkonto ist kein Mitarbeiterdatensatz zugeordnet.');
        }

        if (!in_array($command->sickLeaveType, [SickLeaveType::KrankMitAttest, SickLeaveType::Kindkrank, SickLeaveType::Karenztag], true)) {
            throw new AbsenceRequestsValidationException('Bitte waehlen Sie "Krank (Attest)" (KA), "Krank (Kind)" (KK) oder "Krank (Karenz)" (KO).');
        }

        try {
            $startDate = WorkdayRangeExpander::parseIsoDate($command->startDateIso, 'Startdatum');
            $endDate = WorkdayRangeExpander::parseIsoDate($command->endDateIso, 'Enddatum');
            $isoYears = $this->rangeExpander->resolveIsoYears($command->startDateIso, $command->endDateIso);
        } catch (\InvalidArgumentException $exception) {
            throw new AbsenceRequestsValidationException($exception->getMessage(), previous: $exception);
        }

        $now = $this->clock->now();

        $executeCommit = function () use ($command, $facility, $linkedStaffId, $startDate, $endDate, $isoYears, $now): array {
            if ($this->entityManager !== null) {
                $connection = $this->entityManager->getConnection();
                if (!$connection->getDatabasePlatform() instanceof SQLitePlatform) {
                    $connection->fetchAllAssociative(
                        'SELECT id FROM staff_members WHERE facility_id = :fid AND staff_id = :sid FOR UPDATE',
                        [
                            'fid' => $command->facilityId->toString(),
                            'sid' => $linkedStaffId->toString(),
                        ],
                    );
                }
            }

            $snapshotsByYear = $this->workspaceSupport->loadSnapshotsForYears($command->facilityId, $isoYears);
            if ($snapshotsByYear === []) {
                throw new AbsenceRequestsValidationException('Fuer das betroffene Planungsjahr ist derzeit kein Arbeitsbereich geladen.');
            }

            $staff = $this->workspaceSupport->findStaffMember($snapshotsByYear, $linkedStaffId);
            if ($staff === null) {
                throw new AbsenceRequestsNotFoundException('Ihr Mitarbeiterdatensatz wurde im Arbeitsbereich nicht gefunden.');
            }

            $noticesByYearWeek = WorkdayRangeExpander::extractFacilityDayNoticesByYearWeek($snapshotsByYear);

            try {
                $workdays = $this->rangeExpander->expand($command->startDateIso, $command->endDateIso, $noticesByYearWeek);
            } catch (\InvalidArgumentException $exception) {
                throw new AbsenceRequestsValidationException($exception->getMessage(), previous: $exception);
            }

            if ($workdays === []) {
                throw new AbsenceRequestsValidationException('Der gewaehlte Zeitraum enthaelt keine Werktage (Mo-Fr ausserhalb von Feiertagen).');
            }

            if ($command->sickLeaveType === SickLeaveType::Karenztag) {
                $maxKarenzDays = $facility->effectiveMaxKarenzDaysPerYear;
                if ($maxKarenzDays <= 0) {
                    throw new AbsenceRequestsValidationException('Karenztage ohne Attest (KO) sind fuer diese Einrichtung deaktiviert (0 Tage/Jahr). Bitte waehlen Sie "Krank (Attest)" (KA).');
                }

                /** @var array<int, list<string>> $requestedByCalendarYear */
                $requestedByCalendarYear = [];
                foreach ($workdays as $slot) {
                    $calYear = (int) substr($slot->dateIso, 0, 4);
                    $requestedByCalendarYear[$calYear][] = $slot->dateIso;
                }

                $existingDatesByYear = $this->workspaceSupport->collectUsedKarenzDatesByCalendarYear(
                    facilityId: $command->facilityId,
                    staffId: $linkedStaffId,
                    calendarYears: array_keys($requestedByCalendarYear),
                    preloadedSnapshotsByYear: $snapshotsByYear,
                );

                foreach ($requestedByCalendarYear as $calYear => $requestedDates) {
                    $combined = $existingDatesByYear[$calYear] ?? [];
                    $alreadyUsedCount = count($combined);
                    foreach ($requestedDates as $dateIso) {
                        $combined[$dateIso] = true;
                    }
                    if (count($combined) > $maxKarenzDays) {
                        $remaining = max(0, $maxKarenzDays - $alreadyUsedCount);
                        throw new AbsenceRequestsValidationException(sprintf('Das Karenztag-Limit fuer %d (%d von %d Tagen bereits genutzt, %d verbleibend) wuerde ueberschritten. Bitte waehlen Sie stattdessen "Krank (Attest)" (KA).', $calYear, $alreadyUsedCount, $maxKarenzDays, $remaining));
                    }
                }
            }

            $anyWorkspaceChanged = false;
            foreach ($snapshotsByYear as $snapshot) {
                $effectiveCatalog = AbsenceCodeCatalog::withScheduleCodeCatalog(
                    $facility->effectiveScheduleCodeCatalog($snapshot->scheduleCodeTemplates),
                );
                $updated = $this->scheduleApplier->replaceAbsenceWithSickLeave(
                    snapshot: $snapshot,
                    staffId: $linkedStaffId,
                    workdays: $workdays,
                    canonicalSickDayNote: $command->sickLeaveType->value,
                    catalogOverride: $effectiveCatalog,
                );

                if ($updated !== $snapshot) {
                    $this->workspaceSupport->persistChangedWeeks($snapshot, $updated);
                    $anyWorkspaceChanged = true;
                }
            }

            $adjustmentSummaries = $this->absenceOverrideService?->resolveOverlappingRequests(
                facilityId: $command->facilityId,
                staffId: $linkedStaffId,
                sickLeaveType: $command->sickLeaveType,
                sickStartDate: $startDate,
                sickEndDate: $endDate,
                sickWorkdays: $workdays,
                noticesByYearWeek: $noticesByYearWeek,
                now: $now,
            ) ?? [];

            // Strict DSGVO: NEVER store a medical reason/note for self-service sick reports!
            $record = new SickLeaveRecordEntity(
                id: $this->idGenerator->generateUuidV7(),
                facilityId: $command->facilityId,
                staffId: $linkedStaffId,
                sickLeaveType: $command->sickLeaveType,
                startDate: $startDate,
                endDate: $endDate,
                recordedByUserId: $command->actor->getActorUserId(),
                note: null,
                createdAt: $now,
                source: SickLeaveRecordEntity::SOURCE_SELF_SERVICE,
            );
            $this->sickLeaveRepository->save($record);

            return [$staff, $workdays, $anyWorkspaceChanged, $adjustmentSummaries];
        };

        if ($this->entityManager !== null) {
            $connection = $this->entityManager->getConnection();
            $connection->beginTransaction();

            try {
                /** @var array{0: StaffMemberRecord, 1: list<WorkdaySlot>, 2: bool, 3: list<string>} $committed */
                $committed = $executeCommit();
                $this->entityManager->flush();
                $connection->commit();
            } catch (\Throwable $exception) {
                if ($connection->isTransactionActive()) {
                    $connection->rollBack();
                }

                throw $exception;
            }
        } else {
            /** @var array{0: StaffMemberRecord, 1: list<WorkdaySlot>, 2: bool, 3: list<string>} $committed */
            $committed = $executeCommit();
        }

        [$staff, $workdays, $anyWorkspaceChanged, $adjustmentSummaries] = $committed;

        if ($anyWorkspaceChanged && $this->signatureChangeNotifier !== null) {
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
                        facilityId: $command->facilityId,
                        staffId: $linkedStaffId,
                        year: $affectedYear,
                        month: $affectedMonth,
                        source: 'absence_requests.self_sick_report',
                        actor: $command->actor,
                    );
                }
            } catch (\Throwable $exception) {
                $this->logger?->error('Post-commit signature change notification failed after self sick report: {message}', [
                    'message' => $exception->getMessage(),
                ]);
            }
        }

        if ($this->notificationDispatcher !== null) {
            try {
                $recipientMap = [];
                if ($this->recipientLookup !== null) {
                    foreach ($this->recipientLookup->findSensitiveFacilityRecipientIds($facility->id, $staff->areaId) as $userId) {
                        $recipientMap[$userId->toString()] = $userId;
                    }
                }

                if ($this->leadApprovalPolicy !== null && $this->leadApprovalPolicy->requiresLeadApprovalForStaff($facility->id, $linkedStaffId)) {
                    foreach ($this->leadApprovalPolicy->assignedApproverUserIds($facility->id) as $approverId) {
                        $recipientMap[$approverId->toString()] = $approverId;
                    }
                }

                $recipientIds = array_values($recipientMap);
                $actorUserId = $command->actor->getActorUserId();
                $dateRange = $startDate->format('Y-m-d') === $endDate->format('Y-m-d')
                    ? $startDate->format('d.m.Y')
                    : sprintf('%s - %s', $startDate->format('d.m.Y'), $endDate->format('d.m.Y'));
                $typeLabel = match ($command->sickLeaveType) {
                    SickLeaveType::KrankMitAttest => 'Krank (Attest) [KA]',
                    SickLeaveType::Kindkrank => 'Krank (Kind) [KK]',
                    SickLeaveType::Karenztag => 'Krank (Karenz) [KO]',
                };
                $notificationBody = sprintf(
                    '%s hat sich fuer %s krankgemeldet (%s). Der Dienstplan wurde automatisch aktualisiert.',
                    $staff->displayName,
                    $dateRange,
                    $typeLabel,
                );
                if ($adjustmentSummaries !== []) {
                    $notificationBody .= ' '.implode(' ', $adjustmentSummaries);
                }

                foreach ($recipientIds as $recipientUserId) {
                    if ($recipientUserId->equals($actorUserId)) {
                        continue;
                    }

                    $this->notificationDispatcher->dispatch(new NotificationDispatchItem(
                        recipientUserId: $recipientUserId,
                        facilityId: $facility->id,
                        type: NotificationType::SickReportSubmitted,
                        title: sprintf('Krankmeldung eingegangen: %s (%s)', $staff->displayName, $dateRange),
                        body: $notificationBody,
                        actionUrl: sprintf('/facilities/%s/requests?tab=approvals', $facility->id->toString()),
                    ));
                }
            } catch (\Throwable $exception) {
                $this->logger?->error('Post-commit notification dispatch failed after self sick report: {message}', [
                    'message' => $exception->getMessage(),
                ]);
            }
        }

        return new RecordSickLeaveResult(
            affectedWorkdaysCount: count($workdays),
            adjustmentSummaries: $adjustmentSummaries,
        );
    }
}
