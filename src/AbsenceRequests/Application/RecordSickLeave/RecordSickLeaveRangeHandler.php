<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Application\RecordSickLeave;

use App\AbsenceRequests\Application\AbsenceRequestsAccessDeniedException;
use App\AbsenceRequests\Application\AbsenceRequestsNotFoundException;
use App\AbsenceRequests\Application\AbsenceRequestsValidationException;
use App\AbsenceRequests\Application\Port\SickLeaveRecordRepositoryInterface;
use App\AbsenceRequests\Application\Security\AbsenceRequestsAccessPolicy;
use App\AbsenceRequests\Application\Support\SickLeaveAbsenceOverrideService;
use App\AbsenceRequests\Application\Support\WorkspaceAbsenceSupport;
use App\AbsenceRequests\Domain\AbsenceScheduleApplier;
use App\AbsenceRequests\Domain\WorkdayRangeExpander;
use App\AbsenceRequests\Domain\WorkdaySlot;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\SickLeaveRecordEntity;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Reporting\TimesheetSignatureChangeNotifierInterface;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\IdGeneratorInterface;
use App\ShiftPlanning\Domain\AbsenceCodeCatalog;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

final readonly class RecordSickLeaveRangeHandler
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
        private ?SickLeaveAbsenceOverrideService $absenceOverrideService = null,
        private ?TimesheetSignatureChangeNotifierInterface $signatureChangeNotifier = null,
        private ?EntityManagerInterface $entityManager = null,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function handle(RecordSickLeaveRangeCommand $command): RecordSickLeaveResult
    {
        $facility = $this->facilityDirectory->findSummaryById($command->facilityId);
        if ($facility === null) {
            throw new AbsenceRequestsNotFoundException('Einrichtung wurde nicht gefunden.');
        }

        if (!$this->accessPolicy->canManageRequests($command->actor, $facility)) {
            throw new AbsenceRequestsAccessDeniedException('Keine Berechtigung zum Erfassen von Krankmeldungen.');
        }

        try {
            $startDate = WorkdayRangeExpander::parseIsoDate($command->startDateIso, 'Startdatum');
            $endDate = WorkdayRangeExpander::parseIsoDate($command->endDateIso, 'Enddatum');
            $isoYears = $this->rangeExpander->resolveIsoYears($command->startDateIso, $command->endDateIso);
        } catch (\InvalidArgumentException $exception) {
            throw new AbsenceRequestsValidationException($exception->getMessage(), previous: $exception);
        }

        $now = $this->clock->now();

        $executeCommit = function () use ($command, $facility, $startDate, $endDate, $isoYears, $now): array {
            if ($this->entityManager !== null) {
                $connection = $this->entityManager->getConnection();
                if (!$connection->getDatabasePlatform() instanceof SQLitePlatform) {
                    $connection->fetchAllAssociative(
                        'SELECT id FROM staff_members WHERE facility_id = :fid AND staff_id = :sid FOR UPDATE',
                        [
                            'fid' => $command->facilityId->toString(),
                            'sid' => $command->staffId->toString(),
                        ],
                    );
                }
            }

            $snapshotsByYear = $this->workspaceSupport->loadSnapshotsForYears($command->facilityId, $isoYears);
            if ($snapshotsByYear === []) {
                throw new AbsenceRequestsValidationException('Fuer das betroffene Planungsjahr ist derzeit kein Arbeitsbereich geladen.');
            }

            $staff = $this->workspaceSupport->findStaffMember($snapshotsByYear, $command->staffId);
            if ($staff === null) {
                throw new AbsenceRequestsNotFoundException('Mitarbeiterdatensatz wurde im Arbeitsbereich nicht gefunden.');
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

            $anyWorkspaceChanged = false;
            foreach ($snapshotsByYear as $snapshot) {
                $effectiveCatalog = AbsenceCodeCatalog::withScheduleCodeCatalog(
                    $facility->effectiveScheduleCodeCatalog($snapshot->scheduleCodeTemplates),
                );
                $updated = $this->scheduleApplier->replaceAbsenceWithSickLeave(
                    snapshot: $snapshot,
                    staffId: $command->staffId,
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
                staffId: $command->staffId,
                sickLeaveType: $command->sickLeaveType,
                sickStartDate: $startDate,
                sickEndDate: $endDate,
                sickWorkdays: $workdays,
                noticesByYearWeek: $noticesByYearWeek,
                now: $now,
            ) ?? [];

            $record = new SickLeaveRecordEntity(
                id: $this->idGenerator->generateUuidV7(),
                facilityId: $command->facilityId,
                staffId: $command->staffId,
                sickLeaveType: $command->sickLeaveType,
                startDate: $startDate,
                endDate: $endDate,
                recordedByUserId: $command->actor->getActorUserId(),
                note: $command->note,
                createdAt: $now,
            );
            $this->sickLeaveRepository->save($record);

            return [$workdays, $anyWorkspaceChanged, $adjustmentSummaries];
        };

        if ($this->entityManager !== null) {
            $connection = $this->entityManager->getConnection();
            $connection->beginTransaction();

            try {
                /** @var array{0: list<WorkdaySlot>, 1: bool, 2: list<string>} $committed */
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
            /** @var array{0: list<WorkdaySlot>, 1: bool, 2: list<string>} $committed */
            $committed = $executeCommit();
        }

        [$workdays, $anyWorkspaceChanged, $adjustmentSummaries] = $committed;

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
                        staffId: $command->staffId,
                        year: $affectedYear,
                        month: $affectedMonth,
                        source: 'absence_requests.record_sick_leave',
                        actor: $command->actor,
                    );
                }
            } catch (\Throwable $exception) {
                $this->logger?->error('Post-commit signature change notification failed after sick leave recording: {message}', [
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
