<?php

declare(strict_types=1);

namespace App\TimeTracking\Infrastructure\Persistence;

use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\TimeTracking\ApplyApprovedTimeCorrectionInterface;
use App\Contracts\TimeTracking\ApprovedTimeCorrectionInput;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\StaffEmploymentResolver;
use App\Contracts\Workspace\StaffMemberRecord;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\IdGeneratorInterface;
use App\SharedKernel\Domain\StaffId;
use App\ShiftPlanning\Domain\BreakCalculationMode;
use App\TimeTracking\Application\Port\TimeRecordRepositoryInterface;
use App\TimeTracking\Application\Port\TimeRecordRevisionRepositoryInterface;
use App\TimeTracking\Application\TimeTrackingDisabledException;
use App\TimeTracking\Application\TimeTrackingNotFoundException;
use App\TimeTracking\Domain\TimeInterval;
use App\TimeTracking\Domain\TrackedWorkTimeCalculator;
use App\TimeTracking\Infrastructure\Persistence\Entity\TimeRecordEntity;
use App\TimeTracking\Infrastructure\Persistence\Entity\TimeRecordRevisionEntity;
use Doctrine\ORM\EntityManagerInterface;

final readonly class DoctrineApprovedTimeCorrectionApplier implements ApplyApprovedTimeCorrectionInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private FacilityDirectoryInterface $facilityDirectory,
        private PlanningWorkspaceRepositoryInterface $workspaceRepository,
        private TimeRecordRepositoryInterface $timeRecordRepository,
        private TimeRecordRevisionRepositoryInterface $revisionRepository,
        private ClockInterface $clock,
        private IdGeneratorInterface $idGenerator,
        private TrackedWorkTimeCalculator $calculator = new TrackedWorkTimeCalculator(),
    ) {
    }

    public function applyApprovedCorrection(ApprovedTimeCorrectionInput $input): void
    {
        $facility = $this->facilityDirectory->findSummaryById($input->facilityId);
        if ($facility === null) {
            throw new TimeTrackingNotFoundException('Einrichtung wurde nicht gefunden.');
        }

        if (!$facility->timeTrackingEnabled) {
            throw new TimeTrackingDisabledException('Die Live-Stempeluhr ist fuer diese Einrichtung derzeit nicht aktiviert.');
        }

        $workDate = \DateTimeImmutable::createFromFormat('!Y-m-d', $input->workDateIso);
        if ($workDate === false || $workDate->format('Y-m-d') !== $input->workDateIso) {
            throw new \InvalidArgumentException('Ungueltiges Korrekturdatum.');
        }

        $staff = $this->findStaffMember(
            $input->facilityId,
            $input->staffId,
            (int) $workDate->format('Y'),
            $facility->planningYear,
        );
        $isMinor = $staff !== null && (new StaffEmploymentResolver())->isMinorOnDate($staff, $workDate);

        $now = $this->clock->now();
        $timezone = $now->getTimezone();

        $startAt = new \DateTimeImmutable(
            sprintf('%s %02d:%02d:00', $input->workDateIso, $input->proposedStartHour, $input->proposedStartMinute),
            $timezone,
        );
        $endDateIso = $input->proposedEndsNextDay
            ? $workDate->modify('+1 day')->format('Y-m-d')
            : $input->workDateIso;
        $endAt = new \DateTimeImmutable(
            sprintf('%s %02d:%02d:00', $endDateIso, $input->proposedEndHour, $input->proposedEndMinute),
            $timezone,
        );

        if ($endAt <= $startAt) {
            throw new \InvalidArgumentException('Die Endzeit der Arbeitszeitkorrektur muss nach der Startzeit liegen.');
        }

        $segments = [new TimeInterval($startAt, $endAt)];
        $breakMode = match ($facility->breakCalculationSetting) {
            BreakCalculationSetting::MinuteExact => BreakCalculationMode::MinuteExact,
            BreakCalculationSetting::FullDeduction => BreakCalculationMode::FullDeduction,
        };

        $calculation = $this->calculator->calculate(
            segments: $segments,
            breaks: [],
            isMinor: $isMinor,
            breakMode: $breakMode,
            overrideStampedBreakMinutes: $input->proposedBreakMinutes,
        );

        $this->entityManager->wrapInTransaction(function () use ($input, $workDate, $segments, $calculation, $now): void {
            $existingRecord = $this->timeRecordRepository->findByFacilityStaffAndDate(
                $input->facilityId,
                $input->staffId,
                $workDate,
            );

            $previousSnapshot = $existingRecord?->toRevisionSnapshot();

            $record = $existingRecord ?? new TimeRecordEntity(
                id: $this->idGenerator->generateUuidV7(),
                facilityId: $input->facilityId,
                staffId: $input->staffId,
                workDate: $workDate,
                now: $now,
            );

            $record->applyRetroactiveEdit(
                newSegments: $segments,
                newBreaks: [],
                calculation: $calculation,
                now: $now,
            );

            // Employee explicitly requested these exact times; mark as confirmed by employee immediately.
            $record->confirmByEmployee($now);

            $revisionReason = sprintf(
                'Genehmigter Mitarbeiter-Korrekturantrag (%s): %s',
                $input->correctionRequestId,
                trim($input->employeeReason),
            );

            $revision = new TimeRecordRevisionEntity(
                id: $this->idGenerator->generateUuidV7(),
                timeRecordId: $record->getId(),
                facilityId: $input->facilityId,
                staffId: $input->staffId,
                workDate: $workDate,
                editedByUserId: $input->approvedByUserId,
                editedByDisplayName: $input->approvedByDisplayName,
                editedAt: $now,
                reason: $revisionReason,
                previousSnapshotJson: $previousSnapshot,
                newSnapshotJson: $record->toRevisionSnapshot(),
            );
            $revision->recordEmployeeDecision(
                decision: TimeRecordRevisionEntity::DECISION_CONFIRMED,
                note: 'Bestaetigt durch eigenen Korrekturantrag des Mitarbeiters.',
                decidedAt: $now,
            );

            $this->timeRecordRepository->save($record);
            $this->revisionRepository->save($revision);
        });
    }

    private function findStaffMember(
        FacilityId $facilityId,
        StaffId $staffId,
        int $workYear,
        int $fallbackYear,
    ): ?StaffMemberRecord {
        $snapshot = $this->workspaceRepository->load($facilityId, $workYear);
        if ($snapshot === null && $fallbackYear !== $workYear) {
            $snapshot = $this->workspaceRepository->load($facilityId, $fallbackYear);
        }

        if ($snapshot === null) {
            return null;
        }

        foreach ($snapshot->staffMembers as $member) {
            if ($member->id->equals($staffId)) {
                return $member;
            }
        }

        return null;
    }
}
