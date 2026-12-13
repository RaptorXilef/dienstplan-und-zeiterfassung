<?php

declare(strict_types=1);

namespace App\TimeTracking\Application\ClockAction;

use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilityStorageMode;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\IdGeneratorInterface;
use App\SharedKernel\Domain\StaffId;
use App\ShiftPlanning\Domain\BreakCalculationMode;
use App\TimeTracking\Application\Port\TimeRecordRepositoryInterface;
use App\TimeTracking\Application\Security\TimeTrackingAccessPolicy;
use App\TimeTracking\Application\TimeTrackingAccessDeniedException;
use App\TimeTracking\Application\TimeTrackingDisabledException;
use App\TimeTracking\Application\TimeTrackingNotFoundException;
use App\TimeTracking\Domain\PunchStateMachine;
use App\TimeTracking\Domain\TrackedWorkTimeCalculator;
use App\TimeTracking\Infrastructure\Persistence\Entity\TimeRecordEntity;

final readonly class ClockActionHandler
{
    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private PlanningWorkspaceRepositoryInterface $workspaceRepository,
        private TimeRecordRepositoryInterface $timeRecordRepository,
        private ClockInterface $clock,
        private IdGeneratorInterface $idGenerator,
        private PunchStateMachine $stateMachine = new PunchStateMachine(),
        private TrackedWorkTimeCalculator $calculator = new TrackedWorkTimeCalculator(),
        private TimeTrackingAccessPolicy $accessPolicy = new TimeTrackingAccessPolicy(),
    ) {
    }

    public function handle(ClockActionCommand $command): TimeRecordEntity
    {
        $facility = $this->facilityDirectory->findSummaryById($command->facilityId);
        if ($facility === null) {
            throw new TimeTrackingNotFoundException('Einrichtung wurde nicht gefunden.');
        }

        if (!$this->accessPolicy->canClockOwn($command->actor, $facility)) {
            throw new TimeTrackingAccessDeniedException('Sie besitzen keine Berechtigung zum eigenen Stempeln oder Ihrem Konto ist kein Mitarbeiterdatensatz zugeordnet.');
        }

        if (!$facility->timeTrackingEnabled || $facility->storageMode !== FacilityStorageMode::Database) {
            throw new TimeTrackingDisabledException('Die Live-Stempeluhr ist fuer diese Einrichtung derzeit nicht aktiviert.');
        }

        $linkedStaffId = $command->actor->getLinkedStaffId();
        if ($linkedStaffId === null) {
            throw new TimeTrackingAccessDeniedException('Ihrem Benutzerkonto ist kein Mitarbeiterdatensatz zugeordnet.');
        }

        $now = $this->clock->now();
        $today = $this->clock->today()->setTime(0, 0, 0);

        $record = $this->timeRecordRepository->findByFacilityStaffAndDate(
            $command->facilityId,
            $linkedStaffId,
            $today,
        );

        if ($record === null) {
            $record = new TimeRecordEntity(
                id: $this->idGenerator->generateUuidV7(),
                facilityId: $command->facilityId,
                staffId: $linkedStaffId,
                workDate: $today,
                now: $now,
            );
        }

        $newState = $this->stateMachine->apply($record->toPunchState(), $command->action, $now);

        $isMinor = $this->resolveIsMinor($command->facilityId, $linkedStaffId, (int) $today->format('Y'), $facility->planningYear);
        $breakMode = $this->resolveBreakMode($facility->breakCalculationSetting);

        $calculation = $this->calculator->calculate(
            segments: $newState->segments,
            breaks: $newState->breaks,
            isMinor: $isMinor,
            breakMode: $breakMode,
        );

        $record->applyPunchTransition($newState, $calculation, $now);
        $this->timeRecordRepository->save($record);

        return $record;
    }

    private function resolveIsMinor(
        \App\SharedKernel\Domain\FacilityId $facilityId,
        StaffId $staffId,
        int $workYear,
        int $fallbackYear,
    ): bool {
        $snapshot = $this->workspaceRepository->load($facilityId, $workYear);
        if ($snapshot === null && $fallbackYear !== $workYear) {
            $snapshot = $this->workspaceRepository->load($facilityId, $fallbackYear);
        }

        if ($snapshot === null) {
            return false;
        }

        foreach ($snapshot->staffMembers as $member) {
            if ($member->id->equals($staffId)) {
                return $member->isMinor;
            }
        }

        return false;
    }

    private function resolveBreakMode(BreakCalculationSetting $setting): BreakCalculationMode
    {
        return match ($setting) {
            BreakCalculationSetting::MinuteExact => BreakCalculationMode::MinuteExact,
            BreakCalculationSetting::FullDeduction => BreakCalculationMode::FullDeduction,
        };
    }
}
