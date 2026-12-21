<?php

declare(strict_types=1);

namespace App\TimeTracking\Application\ClockAction;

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
use App\TimeTracking\Application\Security\TimeTrackingAccessPolicy;
use App\TimeTracking\Application\TimeTrackingAccessDeniedException;
use App\TimeTracking\Application\TimeTrackingDisabledException;
use App\TimeTracking\Application\TimeTrackingNotFoundException;
use App\TimeTracking\Domain\BillingTimeChoice;
use App\TimeTracking\Domain\BillingTimeChoiceEvaluator;
use App\TimeTracking\Domain\PunchAction;
use App\TimeTracking\Domain\PunchState;
use App\TimeTracking\Domain\PunchStateMachine;
use App\TimeTracking\Domain\TimeInterval;
use App\TimeTracking\Domain\TimeTrackingReasonPresets;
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
        private ?PlannedShiftLookupInterface $plannedShiftLookup = null,
        private PunchStateMachine $stateMachine = new PunchStateMachine(),
        private TrackedWorkTimeCalculator $calculator = new TrackedWorkTimeCalculator(),
        private BillingTimeChoiceEvaluator $choiceEvaluator = new BillingTimeChoiceEvaluator(),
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

        $record = $this->timeRecordRepository->findByFacilityStaffAndDate(
            $command->facilityId,
            $linkedStaffId,
            $today,
        );

        $record ??= new TimeRecordEntity(
            id: $this->idGenerator->generateUuidV7(),
            facilityId: $command->facilityId,
            staffId: $linkedStaffId,
            workDate: $today,
            now: $now,
        );

        $plannedShift = $this->plannedShiftLookup?->findForEmployeeOnDate(
            $command->facilityId,
            $linkedStaffId,
            $todayIso,
        );

        $staffMember = $this->findStaffMember($command->facilityId, $linkedStaffId, $today, $facility->planningYear);
        $remoteWorkAllowed = $staffMember !== null && $staffMember->remoteWorkAllowed;

        $effectiveWorkLocation = WorkLocation::OnSite;
        if ($command->action === PunchAction::CheckIn) {
            if ($command->workLocation === WorkLocation::Remote) {
                if (!$remoteWorkAllowed) {
                    throw new TimeTrackingAccessDeniedException('Homeoffice / Telearbeit ist fuer Ihr Mitarbeiterprofil nicht freigeschaltet.');
                }
                if ($command->isKioskRequest && !$command->actor->isKioskRemoteToggleAllowed()) {
                    throw new TimeTrackingAccessDeniedException('Die manuelle Homeoffice-Umschaltung am Einrichtungs-Kiosk ist in Ihren Kontoeinstellungen nicht aktiviert.');
                }
                $effectiveWorkLocation = WorkLocation::Remote;
            } elseif ($command->workLocation === WorkLocation::OnSite) {
                $effectiveWorkLocation = WorkLocation::OnSite;
            } elseif (!$command->isKioskRequest && $remoteWorkAllowed) {
                $effectiveWorkLocation = $command->actor->getPreferredWorkLocation();
            }
        }

        // Tier 3: ALWAYS transition immutable physical punch state with real $now timestamp
        $newPhysicalState = $this->stateMachine->apply(
            $record->toPhysicalPunchState(),
            $command->action,
            $now,
            $effectiveWorkLocation,
        );

        $existingBilledSegments = $record->getSegments();
        $billedSegments = $existingBilledSegments;
        $plannedShiftSummary = $plannedShift?->formatSummary() ?? $record->getPlannedShiftSummary();
        $resolvedStartChoice = $record->getBillingStartChoice() !== null
            ? BillingTimeChoice::tryFrom($record->getBillingStartChoice())
            : null;
        $resolvedEndChoice = $record->getBillingEndChoice() !== null
            ? BillingTimeChoice::tryFrom($record->getBillingEndChoice())
            : null;
        $spontaneousWithoutBreak = $record->isSpontaneousOvertimeWithoutBreak();
        $spontaneousReason = $record->getSpontaneousOvertimeReason();
        $earlyStartReason = $record->getEarlyStartReason();
        $earlyStartMinutes = $record->getEarlyStartMinutes();
        $updateEarlyStartReason = false;
        $rawExistingStartChoice = $record->getBillingStartChoice();

        if ($command->action === PunchAction::CheckIn) {
            if (count($newPhysicalState->segments) === 1) {
                $chosenStart = $command->billingStartChoice ?? BillingTimeChoice::Physical;
                $resolvedStartChoice = $chosenStart;
                $billedStart = $this->choiceEvaluator->resolveBilledStart($now, $plannedShift, $chosenStart);
                $billedSegments = [new TimeInterval($billedStart, null, $effectiveWorkLocation)];

                $updateEarlyStartReason = true;
                $earlyStartReason = null;
                $earlyStartMinutes = 0;

                if ($plannedShift !== null) {
                    $plannedStart = $plannedShift->plannedStartDateTime($now->getTimezone());
                    if ($billedStart < $plannedStart) {
                        $earlyStartMinutes = intdiv($plannedStart->getTimestamp() - $billedStart->getTimestamp(), 60);
                        $combinedEarlyReason = TimeTrackingReasonPresets::combinePresetAndNote(
                            $command->earlyStartReasonPreset,
                            $command->earlyStartReason,
                        );
                        if ($combinedEarlyReason !== null && mb_strlen($combinedEarlyReason) > 500) {
                            throw new \InvalidArgumentException('Die Begruendung fuer den frueheren Beginn darf hoechstens 500 Zeichen lang sein.');
                        }
                        $earlyStartReason = $combinedEarlyReason;
                    }
                }
            } else {
                $billedSegments[] = new TimeInterval($now, null, $effectiveWorkLocation);
            }
        } elseif ($command->action === PunchAction::CheckOut) {
            $combinedCheckoutReason = TimeTrackingReasonPresets::combinePresetAndNote(
                $command->spontaneousOvertimeReasonPreset,
                $command->spontaneousOvertimeReason,
            );
            if ($combinedCheckoutReason !== null && mb_strlen($combinedCheckoutReason) > 500) {
                throw new \InvalidArgumentException('Die Begruendung beim Auschecken darf hoechstens 500 Zeichen lang sein.');
            }

            if (
                $command->spontaneousOvertimeWithoutBreak
                && ($combinedCheckoutReason === null || mb_strlen($combinedCheckoutReason) < TimeTrackingReasonPresets::MIN_CUSTOM_NOTE_LENGTH)
            ) {
                throw new \InvalidArgumentException('Fuer spontane Mehrzeit ohne Pause ist eine Begruendung erforderlich.');
            }

            $spontaneousWithoutBreak = $command->spontaneousOvertimeWithoutBreak;
            $spontaneousReason = $combinedCheckoutReason;

            if (count($newPhysicalState->segments) === 1 && $plannedShift !== null) {
                $physicalSegment = $newPhysicalState->segments[0];
                $preservedLocation = $existingBilledSegments[0]->workLocation ?? $physicalSegment->workLocation;
                $chosenEnd = $command->billingEndChoice ?? BillingTimeChoice::Physical;
                $resolvedEndChoice = $chosenEnd;

                if (
                    $command->billingStartChoice === null
                    && $rawExistingStartChoice === 'adjusted'
                    && $existingBilledSegments !== []
                ) {
                    $preservedStart = $existingBilledSegments[0]->startAt;
                    $resolvedEnd = $chosenEnd === BillingTimeChoice::Planned
                        ? $plannedShift->plannedEndDateTime($now->getTimezone())
                        : ($physicalSegment->endAt ?? $now);

                    if ($resolvedEnd <= $preservedStart) {
                        throw new \InvalidArgumentException(sprintf('Die gewaehlte Abrechnungszeit (%s-%s) ist ungueltig, da das Ende nicht nach dem Beginn liegt.', $preservedStart->format('H:i'), $resolvedEnd->format('H:i')));
                    }

                    $billedSegments = [new TimeInterval($preservedStart, $resolvedEnd, $preservedLocation)];
                } else {
                    $chosenStart = $command->billingStartChoice ?? $resolvedStartChoice ?? BillingTimeChoice::Physical;
                    $resolvedStartChoice = $chosenStart;

                    $billedSegments = [
                        $this->choiceEvaluator->resolveBilledSegment(
                            physicalStart: $physicalSegment->startAt,
                            physicalEnd: $physicalSegment->endAt ?? $now,
                            plannedShift: $plannedShift,
                            startChoice: $chosenStart,
                            endChoice: $chosenEnd,
                            workLocation: $preservedLocation,
                        ),
                    ];
                }

                $plannedStart = $plannedShift->plannedStartDateTime($now->getTimezone());
                $finalBilledStart = $billedSegments[0]->startAt;
                if ($finalBilledStart < $plannedStart) {
                    $earlyStartMinutes = intdiv($plannedStart->getTimestamp() - $finalBilledStart->getTimestamp(), 60);
                } else {
                    $earlyStartMinutes = 0;
                    $earlyStartReason = null;
                    $updateEarlyStartReason = true;
                }
            } elseif ($billedSegments !== []) {
                $lastIndex = count($billedSegments) - 1;
                if ($billedSegments[$lastIndex]->isOpen()) {
                    $billedSegments[$lastIndex] = $billedSegments[$lastIndex]->close($now);
                }
            } else {
                $billedSegments = $newPhysicalState->segments;
            }
        }

        $billedState = new PunchState(
            status: $newPhysicalState->status,
            segments: $billedSegments,
            breaks: $newPhysicalState->breaks,
        );

        $isMinor = $staffMember !== null && (new StaffEmploymentResolver())->isMinorOnDate($staffMember, $today);
        $breakMode = $this->resolveBreakMode($facility->breakCalculationSetting);
        $effectiveOvertimeReason = $spontaneousReason ?? $earlyStartReason;

        $calculation = $this->calculator->calculate(
            segments: $billedState->segments,
            breaks: $billedState->breaks,
            isMinor: $isMinor,
            breakMode: $breakMode,
            breakGracePeriodMinutes: $facility->breakGracePeriodMinutes,
            spontaneousOvertimeWithoutBreak: $spontaneousWithoutBreak,
            spontaneousOvertimeReason: $effectiveOvertimeReason,
            plannedGrossMinutes: $plannedShift?->plannedDurationMinutes(),
        );

        $record->applyPunchTransition(
            newState: $billedState,
            calculation: $calculation,
            now: $now,
            physicalState: $newPhysicalState,
            plannedShiftSummary: $plannedShiftSummary,
            billingStartChoice: $resolvedStartChoice?->value,
            billingEndChoice: $resolvedEndChoice?->value,
            spontaneousOvertimeWithoutBreak: $spontaneousWithoutBreak,
            spontaneousOvertimeReason: $spontaneousReason,
            updateEarlyStartReason: $updateEarlyStartReason,
            earlyStartReason: $earlyStartReason,
            earlyStartMinutes: $earlyStartMinutes,
        );
        $this->timeRecordRepository->save($record);

        return $record;
    }

    private function findStaffMember(
        FacilityId $facilityId,
        StaffId $staffId,
        \DateTimeImmutable $today,
        int $fallbackYear,
    ): ?StaffMemberRecord {
        $workYear = (int) $today->format('Y');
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
