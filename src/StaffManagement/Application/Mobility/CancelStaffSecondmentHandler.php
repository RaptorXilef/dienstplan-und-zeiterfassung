<?php

declare(strict_types=1);

namespace App\StaffManagement\Application\Mobility;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Reporting\TimesheetSignatureChangeNotifierInterface;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\SecurityAuditRecorderInterface;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\PublishedWeekSnapshot;
use App\Contracts\Workspace\StaffSecondmentRecord;
use App\Contracts\Workspace\StaffSecondmentRepositoryInterface;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WeekScopedWorkspaceRepositoryInterface;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\IsoWeek;
use App\SharedKernel\Domain\StaffId;
use Doctrine\ORM\EntityManagerInterface;

final readonly class CancelStaffSecondmentHandler
{
    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private StaffSecondmentRepositoryInterface $secondmentRepository,
        private ClockInterface $clock,
        private SecurityAuditRecorderInterface $auditRecorder,
        private StaffMobilityPolicy $mobilityPolicy = new StaffMobilityPolicy(),
        private ?PlanningWorkspaceRepositoryInterface $workspaceRepository = null,
        private ?WeekScopedWorkspaceRepositoryInterface $weekScopedRepository = null,
        private ?TimesheetSignatureChangeNotifierInterface $signatureChangeNotifier = null,
        private ?EntityManagerInterface $entityManager = null,
    ) {
    }

    public function handle(CancelStaffSecondmentCommand $command): StaffSecondmentRecord
    {
        $record = $this->secondmentRepository->findById(trim($command->secondmentId));
        if ($record === null) {
            throw new \InvalidArgumentException('Die ausgewaehlte Abordnung wurde nicht gefunden.');
        }

        if (!$record->isActive()) {
            throw new \InvalidArgumentException('Diese Abordnung wurde bereits storniert.');
        }

        $sourceFacility = $this->facilityDirectory->findSummaryById(FacilityId::fromString($record->sourceFacilityId));
        $targetFacility = $this->facilityDirectory->findSummaryById(FacilityId::fromString($record->targetFacilityId));
        if ($sourceFacility === null || $targetFacility === null) {
            throw new \InvalidArgumentException('Quell- oder Ziel-Einrichtung dieser Abordnung existiert nicht mehr.');
        }

        $this->mobilityPolicy->assertCanManageBetween($command->actor, $sourceFacility, $targetFacility);

        $now = $this->clock->now();
        $todayIso = $this->clock->today()->format('Y-m-d');
        $shortenTo = $command->shortenToDateIso !== null ? trim($command->shortenToDateIso) : null;
        if ($shortenTo === '') {
            $shortenTo = null;
        }

        if ($shortenTo !== null) {
            if (!StaffSecondmentRecord::isValidIsoDate($shortenTo)) {
                throw new \InvalidArgumentException(sprintf('Ungueltiges Enddatum "%s" (erwartet JJJJ-MM-TT).', $shortenTo));
            }
            if ($shortenTo < $record->startDate || $shortenTo >= $record->endDate) {
                throw new \InvalidArgumentException(sprintf('Das vorzeitige Enddatum muss zwischen %s und vor %s liegen.', $record->startDate, $record->endDate));
            }
        }

        $utc = new \DateTimeZone('UTC');
        $removedFromIso = $shortenTo !== null
            ? (new \DateTimeImmutable($shortenTo.' 00:00:00', $utc))->modify('+1 day')->format('Y-m-d')
            : $record->startDate;
        $removedToIso = $record->endDate;

        $executeCancel = function () use (
            $record,
            $command,
            $now,
            $todayIso,
            $shortenTo,
            $removedFromIso,
            $removedToIso,
        ): StaffSecondmentRecord {
            $clearedTargetShiftCount = $this->cleanupOrphanedTargetShifts(
                targetFacilityId: FacilityId::fromString($record->targetFacilityId),
                staffId: StaffId::fromString($record->staffId),
                removedFromIso: $removedFromIso,
                removedToIso: $removedToIso,
                todayIso: $todayIso,
                actor: $command->actor,
            );

            if ($shortenTo !== null) {
                $this->secondmentRepository->shortenEndDate($record->id, $shortenTo);
                $updated = $record->withEndDate($shortenTo);

                $this->auditRecorder->recordAuditEvent(
                    actor: $command->actor,
                    action: 'staff.secondment_cancelled',
                    targetType: 'staff_secondment',
                    targetId: $record->id,
                    metadata: [
                        'mode' => 'shortened',
                        'staff_id' => $record->staffId,
                        'source_facility_id' => $record->sourceFacilityId,
                        'target_facility_id' => $record->targetFacilityId,
                        'previous_end_date' => $record->endDate,
                        'new_end_date' => $shortenTo,
                        'cleared_target_shift_days' => $clearedTargetShiftCount,
                    ],
                );

                return $updated;
            }

            $this->secondmentRepository->cancel($record->id, $command->actor->getActorUserId(), $now);
            $cancelled = $record->withCancelled($command->actor->getActorUserId()->toString(), $now);

            $this->auditRecorder->recordAuditEvent(
                actor: $command->actor,
                action: 'staff.secondment_cancelled',
                targetType: 'staff_secondment',
                targetId: $record->id,
                metadata: [
                    'mode' => 'cancelled',
                    'staff_id' => $record->staffId,
                    'source_facility_id' => $record->sourceFacilityId,
                    'target_facility_id' => $record->targetFacilityId,
                    'start_date' => $record->startDate,
                    'end_date' => $record->endDate,
                    'cleared_target_shift_days' => $clearedTargetShiftCount,
                ],
            );

            return $cancelled;
        };

        if ($this->entityManager !== null) {
            $connection = $this->entityManager->getConnection();
            $connection->beginTransaction();

            try {
                $result = $executeCancel();
                $connection->commit();

                return $result;
            } catch (\Throwable $exception) {
                if ($connection->isTransactionActive()) {
                    $connection->rollBack();
                }

                throw $exception;
            }
        }

        return $executeCancel();
    }

    private function cleanupOrphanedTargetShifts(
        FacilityId $targetFacilityId,
        StaffId $staffId,
        string $removedFromIso,
        string $removedToIso,
        string $todayIso,
        AuthenticatedActorInterface $actor,
    ): int {
        if ($this->workspaceRepository === null || $removedFromIso > $removedToIso) {
            return 0;
        }

        $utc = new \DateTimeZone('UTC');
        $startDate = new \DateTimeImmutable($removedFromIso.' 00:00:00', $utc);
        $endDate = new \DateTimeImmutable($removedToIso.' 00:00:00', $utc);

        /** @var array<int, array<int, array<int, array{iso: string, german: string, year: int, month: int}>>> $datesByIsoYearWeekDay */
        $datesByIsoYearWeekDay = [];
        for ($cursor = $startDate; $cursor <= $endDate; $cursor = $cursor->modify('+1 day')) {
            $isoWeek = IsoWeek::fromDate($cursor);
            $datesByIsoYearWeekDay[$isoWeek->year][$isoWeek->week][(int) $cursor->format('N')] = [
                'iso' => $cursor->format('Y-m-d'),
                'german' => $cursor->format('d.m.Y'),
                'year' => (int) $cursor->format('Y'),
                'month' => (int) $cursor->format('n'),
            ];
        }

        $clearedDaysCount = 0;
        /** @var array<string, array{year: int, month: int}> $touchedMonths */
        $touchedMonths = [];

        foreach ($datesByIsoYearWeekDay as $isoYear => $weeksMap) {
            $snapshot = $this->workspaceRepository->load($targetFacilityId, $isoYear);
            if ($snapshot === null) {
                continue;
            }

            $snapshotModified = false;
            $updatedWeeks = [];
            /** @var list<WeekScheduleRecord> $dirtyWeeks */
            $dirtyWeeks = [];

            foreach ($snapshot->weeks as $weekRecord) {
                if (!isset($weeksMap[$weekRecord->weekNumber])) {
                    $updatedWeeks[] = $weekRecord;
                    continue;
                }

                $daysMap = $weeksMap[$weekRecord->weekNumber];
                $weekChanged = false;

                [$newDraftRows, $draftChanged, $draftCleared, $draftMonths] = $this->clearStaffRowsForDays(
                    rows: $weekRecord->employeeRows,
                    staffId: $staffId,
                    daysMap: $daysMap,
                    todayIso: $todayIso,
                );
                if ($draftChanged) {
                    $weekChanged = true;
                    $clearedDaysCount += $draftCleared;
                    foreach ($draftMonths as $monthKey => $ym) {
                        $touchedMonths[$monthKey] = $ym;
                    }
                }

                $newPublishedSnapshot = $weekRecord->publishedSnapshot;
                if ($weekRecord->publishedSnapshot !== null) {
                    [$newPubRows, $pubChanged, $_pubCleared, $pubMonths] = $this->clearStaffRowsForDays(
                        rows: $weekRecord->publishedSnapshot->employeeRows,
                        staffId: $staffId,
                        daysMap: $daysMap,
                        todayIso: $todayIso,
                    );
                    if ($pubChanged) {
                        $weekChanged = true;
                        $newPublishedSnapshot = new PublishedWeekSnapshot(
                            facilityDayNotices: $weekRecord->publishedSnapshot->facilityDayNotices,
                            employeeRows: $newPubRows,
                        );
                        foreach ($pubMonths as $monthKey => $ym) {
                            $touchedMonths[$monthKey] = $ym;
                        }
                    }
                }

                if ($weekChanged) {
                    $updatedWeek = new WeekScheduleRecord(
                        weekNumber: $weekRecord->weekNumber,
                        facilityDayNotices: $weekRecord->facilityDayNotices,
                        employeeRows: $newDraftRows,
                        publishedAt: $weekRecord->publishedAt,
                        publishedByUserId: $weekRecord->publishedByUserId,
                        publishedSnapshot: $newPublishedSnapshot,
                    );
                    $updatedWeeks[] = $updatedWeek;
                    $dirtyWeeks[] = $updatedWeek;
                    $snapshotModified = true;
                } else {
                    $updatedWeeks[] = $weekRecord;
                }
            }

            if ($snapshotModified) {
                if ($this->weekScopedRepository !== null) {
                    foreach ($dirtyWeeks as $dirtyWeek) {
                        $this->weekScopedRepository->saveWeek($targetFacilityId, $isoYear, $dirtyWeek);
                    }
                } else {
                    $this->workspaceRepository->save($snapshot->withWeeks($updatedWeeks));
                }
            }
        }

        foreach ($touchedMonths as $ym) {
            $this->signatureChangeNotifier?->notifyMonthDataChanged(
                facilityId: $targetFacilityId,
                staffId: $staffId,
                year: $ym['year'],
                month: $ym['month'],
                source: 'staff_management.secondment_cancelled',
                actor: $actor,
            );
        }

        return $clearedDaysCount;
    }

    /**
     * @param list<EmployeeWeekRecord>                                              $rows
     * @param array<int, array{iso: string, german: string, year: int, month: int}> $daysMap
     *
     * @return array{0: list<EmployeeWeekRecord>, 1: bool, 2: int, 3: array<string, array{year: int, month: int}>}
     */
    private function clearStaffRowsForDays(
        array $rows,
        StaffId $staffId,
        array $daysMap,
        string $todayIso,
    ): array {
        $changed = false;
        $clearedCount = 0;
        /** @var array<string, array{year: int, month: int}> $touchedMonths */
        $touchedMonths = [];
        $updatedRows = [];

        foreach ($rows as $row) {
            if (!$row->staffId->equals($staffId)) {
                $updatedRows[] = $row;
                continue;
            }

            $days = $row->days;
            foreach ($daysMap as $dayOfWeek => $info) {
                $entry = $days[$dayOfWeek] ?? null;
                if ($entry === null) {
                    continue;
                }

                $hasPlanned = $entry->allPlannedBlocks() !== [];
                $hasActual = $entry->allActualBlocks() !== [];
                if ($info['iso'] < $todayIso && ($hasPlanned || $hasActual)) {
                    throw new \InvalidArgumentException(sprintf('Fuer vergangene Tage im aufgehobenen Zeitraum bestehen bereits geplante oder erfasste Dienste in der Ziel-Einrichtung (z. B. %s). Bitte verkuerzen Sie die Abordnung stattdessen auf den letzten Arbeitstag.', $info['german']));
                }

                if ($info['iso'] >= $todayIso && $hasPlanned) {
                    $cleaned = new DayEntryRecord(
                        dayOfWeek: $dayOfWeek,
                        block1: null,
                        block2: null,
                        dayNote: $entry->dayNote,
                        manualBreakCorrectionMinutes: $entry->manualBreakCorrectionMinutes,
                        manualOvertimeCorrectionDecimal: $entry->manualOvertimeCorrectionDecimal,
                        manualOvertimeCorrectionMinutes: $entry->manualOvertimeCorrectionMinutes,
                        weeklyHoursOverride: $entry->weeklyHoursOverride,
                        timesheetRemarkOverride: $entry->timesheetRemarkOverride,
                        actualBlock1: $entry->actualBlock1,
                        actualBlock2: $entry->actualBlock2,
                        actualBreakCorrectionMinutes: $entry->actualBreakCorrectionMinutes,
                        actualCorrectionReason: $entry->actualCorrectionReason,
                        actualRecordedByDisplayName: $entry->actualRecordedByDisplayName,
                        dayEvents: $entry->dayEvents,
                        additionalBlocks: [],
                        actualAdditionalBlocks: $entry->actualAdditionalBlocks,
                        employeeTimesheetNote: $entry->employeeTimesheetNote,
                        autoGenerated: false,
                        isFlextimeDay: $entry->isFlextimeDay,
                        flextimeLabel: $entry->flextimeLabel,
                        planningState: null,
                    );

                    $isEmpty = !$cleaned->hasPlannedContent()
                        && !$cleaned->hasActualCorrection()
                        && $cleaned->manualBreakCorrectionMinutes === 0
                        && $cleaned->manualOvertimeCorrectionDecimal === 0.0
                        && $cleaned->manualOvertimeCorrectionMinutes === 0
                        && $cleaned->weeklyHoursOverride === null
                        && $cleaned->timesheetRemarkOverride === null
                        && $cleaned->employeeTimesheetNote === null
                        && $cleaned->dayEvents === [];

                    if ($isEmpty) {
                        unset($days[$dayOfWeek]);
                    } else {
                        $days[$dayOfWeek] = $cleaned;
                    }

                    $changed = true;
                    ++$clearedCount;
                    $monthKey = sprintf('%04d-%02d', $info['year'], $info['month']);
                    $touchedMonths[$monthKey] = ['year' => $info['year'], 'month' => $info['month']];
                }
            }

            if ($days === [] && $row->weeklyWorkDaysOverride === null && !$row->extraRowVisible) {
                continue;
            }

            $updatedRows[] = new EmployeeWeekRecord(
                staffId: $row->staffId,
                days: $days,
                weeklyWorkDaysOverride: $row->weeklyWorkDaysOverride,
                extraRowVisible: $row->extraRowVisible,
            );
        }

        return [$updatedRows, $changed, $clearedCount, $touchedMonths];
    }
}
