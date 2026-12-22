<?php

declare(strict_types=1);

namespace App\TimeTracking\Application\SameDayAdjustment;

use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\TimeTracking\PlannedShiftLookupInterface;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\StaffEmploymentResolver;
use App\Contracts\Workspace\StaffMemberRecord;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\IdGeneratorInterface;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\WorkLocation;
use App\ShiftPlanning\Domain\BreakCalculationMode;
use App\TimeTracking\Application\Port\TimeRecordRepositoryInterface;
use App\TimeTracking\Application\Port\TimeRecordRevisionRepositoryInterface;
use App\TimeTracking\Application\Security\TimeTrackingAccessPolicy;
use App\TimeTracking\Application\TimeTrackingAccessDeniedException;
use App\TimeTracking\Application\TimeTrackingDisabledException;
use App\TimeTracking\Application\TimeTrackingNotFoundException;
use App\TimeTracking\Domain\BillingTimeChoice;
use App\TimeTracking\Domain\PunchSessionStatus;
use App\TimeTracking\Domain\SameDayBillingAdjustmentPolicy;
use App\TimeTracking\Domain\SameDayBillingAdjustmentValidationException;
use App\TimeTracking\Domain\TimeInterval;
use App\TimeTracking\Domain\TimeTrackingReasonPresets;
use App\TimeTracking\Infrastructure\Persistence\Entity\TimeRecordEntity;
use App\TimeTracking\Infrastructure\Persistence\Entity\TimeRecordRevisionEntity;

final readonly class AdjustSameDayBillingHandler
{
    public const string ACTION_NAME = 'adjust_same_day_billing';

    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private PlanningWorkspaceRepositoryInterface $workspaceRepository,
        private TimeRecordRepositoryInterface $timeRecordRepository,
        private TimeRecordRevisionRepositoryInterface $revisionRepository,
        private ClockInterface $clock,
        private IdGeneratorInterface $idGenerator,
        private ?PlannedShiftLookupInterface $plannedShiftLookup = null,
        private SameDayBillingAdjustmentPolicy $policy = new SameDayBillingAdjustmentPolicy(),
        private TimeTrackingAccessPolicy $accessPolicy = new TimeTrackingAccessPolicy(),
        private StaffEmploymentResolver $employmentResolver = new StaffEmploymentResolver(),
    ) {
    }

    public function handle(AdjustSameDayBillingCommand $command): TimeRecordEntity
    {
        $facility = $this->facilityDirectory->findSummaryById($command->facilityId);
        if ($facility === null) {
            throw new TimeTrackingNotFoundException('Einrichtung wurde nicht gefunden.');
        }

        if (!$this->accessPolicy->canClockOwn($command->actor, $facility)) {
            throw new TimeTrackingAccessDeniedException('Sie besitzen keine Berechtigung zum eigenen Stempeln oder Ihrem Konto ist kein Mitarbeiterdatensatz zugeordnet.');
        }

        if (!$facility->timeTrackingEnabled) {
            throw new TimeTrackingDisabledException('Die Live-Stempeluhr ist fuer diese Einrichtung derzeit nicht aktiviert.');
        }

        $linkedStaffId = $command->actor->getLinkedStaffId();
        if ($linkedStaffId === null) {
            throw new TimeTrackingAccessDeniedException('Ihrem Benutzerkonto ist kein Mitarbeiterdatensatz zugeordnet.');
        }

        $now = $this->clock->now();
        $today = $this->clock->today()->setTime(0, 0, 0);
        $todayIso = $today->format('Y-m-d');
        $timezone = $now->getTimezone();

        $record = $this->timeRecordRepository->findByFacilityStaffAndDate(
            $command->facilityId,
            $linkedStaffId,
            $today,
        );

        if ($record === null || !$record->getStaffId()->equals($linkedStaffId)) {
            throw new SameDayBillingAdjustmentValidationException('Es liegt heute noch kein physischer Check-in vor.');
        }

        $currentSegments = $record->getSegments();
        $physicalSegments = $record->getPhysicalSegments();
        $breaks = $record->getBreaks();

        $firstBilled = $currentSegments[0] ?? null;
        $lastBilled = $currentSegments !== [] ? $currentSegments[count($currentSegments) - 1] : null;
        $physicalFirstCheckIn = $physicalSegments[0]->startAt ?? null;
        $physicalLastCheckOut = $physicalSegments !== [] ? $physicalSegments[count($physicalSegments) - 1]->endAt : null;

        $firstBreakStart = $this->findFirstBreakStart($breaks);
        $lastBreakEnd = $this->findLastBreakEnd($breaks);

        $requestedStart = $this->parseOptionalTime(
            rawTime: $command->newBillingStartTime,
            workDateIso: $todayIso,
            timezone: $timezone,
            fieldLabel: 'Abrechnungsbeginn',
            snapCandidates: array_values(array_filter([
                $firstBilled?->startAt,
                $physicalFirstCheckIn,
                $firstBreakStart,
            ])),
        );

        $requestedEnd = $this->parseOptionalTime(
            rawTime: $command->newBillingEndTime,
            workDateIso: $todayIso,
            timezone: $timezone,
            fieldLabel: 'Abrechnungsende',
            snapCandidates: array_values(array_filter([
                $lastBilled?->endAt,
                $physicalLastCheckOut,
                $lastBreakEnd,
            ])),
        );

        try {
            $combinedReason = TimeTrackingReasonPresets::combinePresetAndNote(
                $command->reasonPreset,
                $command->reasonNote,
            ) ?? '';
        } catch (\InvalidArgumentException $exception) {
            throw new SameDayBillingAdjustmentValidationException($exception->getMessage(), 0, $exception);
        }

        $plannedShift = $this->plannedShiftLookup?->findForEmployeeOnDate(
            $command->facilityId,
            $linkedStaffId,
            $todayIso,
        );
        $staffMember = $this->findStaffMember($command->facilityId, $linkedStaffId, (int) $today->format('Y'), $facility->planningYear);
        $isMinor = $staffMember !== null && $this->employmentResolver->isMinorOnDate($staffMember, $today);
        $remoteWorkAllowed = $staffMember !== null && $staffMember->remoteWorkAllowed;

        foreach ($command->segmentWorkLocations as $requestedLocation) {
            if ($requestedLocation === WorkLocation::Remote && !$remoteWorkAllowed) {
                throw new TimeTrackingAccessDeniedException('Homeoffice / Telearbeit ist fuer Ihr Mitarbeiterprofil nicht freigeschaltet.');
            }
        }

        $breakMode = $this->resolveBreakMode($facility->breakCalculationSetting);
        $overrideBreak = $record->getRawStampedBreakMinutes() > 0
            ? $record->getRawStampedBreakMinutes()
            : $record->getStampedBreakMinutes();

        $result = $this->policy->adjust(
            workDate: $record->getWorkDate(),
            today: $today,
            now: $now,
            status: $record->getStatus(),
            confirmationStatus: $record->getConfirmationStatus(),
            currentBilledSegments: $currentSegments,
            physicalSegments: $physicalSegments,
            breaks: $breaks,
            requestedBillingStart: $requestedStart,
            requestedBillingEnd: $requestedEnd,
            truthfulnessConfirmed: $command->truthfulnessConfirmed,
            reason: $combinedReason,
            isMinor: $isMinor,
            breakMode: $breakMode,
            breakGracePeriodMinutes: $facility->breakGracePeriodMinutes,
            spontaneousOvertimeWithoutBreak: $record->isSpontaneousOvertimeWithoutBreak(),
            spontaneousOvertimeReason: $record->getSpontaneousOvertimeReason(),
            plannedGrossMinutes: $plannedShift?->plannedDurationMinutes(),
            overrideStampedBreakMinutes: $overrideBreak,
            requestedSegmentWorkLocations: $command->segmentWorkLocations,
        );

        $billingStartChoice = 'adjusted';
        if ($plannedShift !== null && $result->newBillingStart->format('H:i') === $plannedShift->formatBlock1Start()) {
            $billingStartChoice = BillingTimeChoice::Planned->value;
        } elseif ($physicalFirstCheckIn !== null && $result->newBillingStart->getTimestamp() === $physicalFirstCheckIn->getTimestamp()) {
            $billingStartChoice = BillingTimeChoice::Physical->value;
        }

        $billingEndChoice = null;
        if ($record->getStatus() === PunchSessionStatus::CheckedOut && $result->newBillingEnd !== null) {
            $billingEndChoice = 'adjusted';
            if ($plannedShift !== null && $result->newBillingEnd->format('H:i') === $plannedShift->formatFinalEnd()) {
                $billingEndChoice = BillingTimeChoice::Planned->value;
            } elseif ($physicalLastCheckOut !== null && $result->newBillingEnd->getTimestamp() === $physicalLastCheckOut->getTimestamp()) {
                $billingEndChoice = BillingTimeChoice::Physical->value;
            }
        }

        $earlyStartMinutes = 0;
        $updateEarlyStartReason = false;
        $earlyStartReason = $record->getEarlyStartReason();
        if ($plannedShift !== null) {
            $plannedStartDt = $plannedShift->plannedStartDateTime($timezone);
            if ($result->newBillingStart < $plannedStartDt) {
                $earlyStartMinutes = intdiv($plannedStartDt->getTimestamp() - $result->newBillingStart->getTimestamp(), 60);
                if ($result->newBillingStart->getTimestamp() !== $result->previousBillingStart->getTimestamp() || $earlyStartReason === null) {
                    $updateEarlyStartReason = true;
                    $earlyStartReason = $result->confirmedReason;
                }
            } else {
                $earlyStartMinutes = 0;
                $updateEarlyStartReason = true;
                $earlyStartReason = null;
            }
        }

        $previousSnapshot = $record->toRevisionSnapshot();

        $record->applySameDayBillingAdjustment(
            adjustedSegments: $result->adjustedSegments,
            calculation: $result->calculation,
            now: $now,
            billingStartChoice: $billingStartChoice,
            billingEndChoice: $billingEndChoice,
            earlyStartMinutes: $earlyStartMinutes,
            updateEarlyStartReason: $updateEarlyStartReason,
            earlyStartReason: $earlyStartReason,
        );

        $revision = new TimeRecordRevisionEntity(
            id: $this->idGenerator->generateUuidV7(),
            timeRecordId: $record->getId(),
            facilityId: $command->facilityId,
            staffId: $linkedStaffId,
            workDate: $today,
            editedByUserId: $command->actor->getActorUserId(),
            editedByDisplayName: $command->actor->getDisplayName(),
            editedAt: $now,
            reason: $result->confirmedReason,
            previousSnapshotJson: $previousSnapshot,
            newSnapshotJson: $record->toRevisionSnapshot(),
            revisionType: TimeRecordRevisionEntity::TYPE_EMPLOYEE_SAME_DAY_ADJUSTMENT,
        );
        $revision->recordEmployeeDecision(
            decision: TimeRecordRevisionEntity::DECISION_CONFIRMED,
            note: 'Tagesgleiche Eigenanpassung innerhalb physischer Anwesenheit bestaetigt.',
            decidedAt: $now,
        );

        $this->timeRecordRepository->save($record);
        $this->revisionRepository->save($revision);

        return $record;
    }

    /**
     * @param list<\DateTimeImmutable> $snapCandidates
     */
    private function parseOptionalTime(
        ?string $rawTime,
        string $workDateIso,
        \DateTimeZone $timezone,
        string $fieldLabel,
        array $snapCandidates,
    ): ?\DateTimeImmutable {
        $trimmed = $rawTime !== null ? trim($rawTime) : '';
        if ($trimmed === '') {
            return null;
        }

        if (preg_match('/^(\d{1,2}):(\d{2})$/', $trimmed, $matches) !== 1) {
            throw new SameDayBillingAdjustmentValidationException(sprintf('Ungueltige Uhrzeit fuer %s (Format HH:MM erwartet).', $fieldLabel));
        }

        $hour = (int) $matches[1];
        $minute = (int) $matches[2];
        if ($hour < 0 || $hour > 23 || $minute < 0 || $minute > 59) {
            throw new SameDayBillingAdjustmentValidationException(sprintf('Ungueltige Uhrzeit fuer %s.', $fieldLabel));
        }

        $normalized = sprintf('%02d:%02d', $hour, $minute);
        foreach ($snapCandidates as $candidate) {
            if ($candidate->format('Y-m-d') === $workDateIso && $candidate->format('H:i') === $normalized) {
                return $candidate;
            }
        }

        return new \DateTimeImmutable(sprintf('%s %s:00', $workDateIso, $normalized), $timezone);
    }

    /**
     * @param list<TimeInterval> $breaks
     */
    private function findFirstBreakStart(array $breaks): ?\DateTimeImmutable
    {
        $earliest = null;
        foreach ($breaks as $breakInterval) {
            if ($earliest === null || $breakInterval->startAt < $earliest) {
                $earliest = $breakInterval->startAt;
            }
        }

        return $earliest;
    }

    /**
     * @param list<TimeInterval> $breaks
     */
    private function findLastBreakEnd(array $breaks): ?\DateTimeImmutable
    {
        $latest = null;
        foreach ($breaks as $breakInterval) {
            $boundary = $breakInterval->endAt ?? $breakInterval->startAt;
            if ($latest === null || $boundary > $latest) {
                $latest = $boundary;
            }
        }

        return $latest;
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

    private function resolveBreakMode(BreakCalculationSetting $setting): BreakCalculationMode
    {
        return match ($setting) {
            BreakCalculationSetting::MinuteExact => BreakCalculationMode::MinuteExact,
            BreakCalculationSetting::FullDeduction => BreakCalculationMode::FullDeduction,
        };
    }
}
