<?php

declare(strict_types=1);

namespace App\TimeTracking\Application\Dashboard;

use App\Contracts\AbsenceRequests\RemoteWorkRequestStatusProviderInterface;
use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\TimeTracking\DashboardPunchStatus;
use App\Contracts\TimeTracking\OpenPastTimeRecordSummary;
use App\Contracts\TimeTracking\PlannedShiftLookupInterface;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\OvertimeCreditRepositoryInterface;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffEmploymentResolver;
use App\Contracts\Workspace\StaffMemberRecord;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\IsoWeek;
use App\SharedKernel\Domain\Minutes;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\WorkLocation;
use App\ShiftPlanning\Domain\BreakCalculationMode;
use App\TimeTracking\Application\OvertimeCredits\OvertimeCreditItemView;
use App\TimeTracking\Application\Port\TimeRecordRepositoryInterface;
use App\TimeTracking\Application\Port\TimeRecordRevisionRepositoryInterface;
use App\TimeTracking\Application\Security\TimeTrackingAccessPolicy;
use App\TimeTracking\Application\TimeTrackingAccessDeniedException;
use App\TimeTracking\Application\TimeTrackingNotFoundException;
use App\TimeTracking\Application\View\TimeRecordViewFormatter;
use App\TimeTracking\Domain\BillingTimeChoice;
use App\TimeTracking\Domain\BillingTimeChoiceEvaluator;
use App\TimeTracking\Domain\DayWorkTimelineBuilder;
use App\TimeTracking\Domain\LiveDayWorkSummaryCalculator;
use App\TimeTracking\Domain\PunchSessionStatus;
use App\TimeTracking\Domain\PunchState;
use App\TimeTracking\Domain\TimeEntryConfirmationStatus;
use App\TimeTracking\Domain\TrackedWorkTimeCalculator;

final readonly class LoadEmployeeClockDashboardHandler
{
    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private PlanningWorkspaceRepositoryInterface $workspaceRepository,
        private TimeRecordRepositoryInterface $timeRecordRepository,
        private TimeRecordRevisionRepositoryInterface $revisionRepository,
        private ClockInterface $clock,
        private ?PlannedShiftLookupInterface $plannedShiftLookup = null,
        private ?OvertimeCreditRepositoryInterface $overtimeCreditRepository = null,
        private ?RemoteWorkRequestStatusProviderInterface $remoteWorkStatusProvider = null,
        private TimeTrackingAccessPolicy $accessPolicy = new TimeTrackingAccessPolicy(),
        private TimeRecordViewFormatter $formatter = new TimeRecordViewFormatter(),
        private BillingTimeChoiceEvaluator $choiceEvaluator = new BillingTimeChoiceEvaluator(),
        private LiveDayWorkSummaryCalculator $liveDaySummaryCalculator = new LiveDayWorkSummaryCalculator(),
        private StaffEmploymentResolver $employmentResolver = new StaffEmploymentResolver(),
        private DayWorkTimelineBuilder $timelineBuilder = new DayWorkTimelineBuilder(),
    ) {
    }

    public function handle(LoadEmployeeClockDashboardQuery $query): EmployeeClockDashboardView
    {
        $facility = $this->facilityDirectory->findSummaryById($query->facilityId);
        if ($facility === null) {
            throw new TimeTrackingNotFoundException('Einrichtung wurde nicht gefunden.');
        }

        if (!$this->accessPolicy->canAccessDashboard($query->actor, $facility)) {
            throw new TimeTrackingAccessDeniedException('Kein Zugriff auf die Stempeluhr dieser Einrichtung.');
        }

        $now = $this->clock->now();
        $today = $this->clock->today()->setTime(0, 0, 0);
        $todayIso = $today->format('Y-m-d');
        $todayLabel = $today->format('d.m.Y');

        $isEnabled = $facility->timeTrackingEnabled;
        $canClockOwn = $isEnabled && $this->accessPolicy->canClockOwn($query->actor, $facility);
        $canViewOverview = $this->accessPolicy->canViewAll($query->actor, $facility);

        $linkedStaffId = $query->actor->getLinkedStaffId();
        [$linkedStaffMember, $todayPublishedEntry] = $linkedStaffId !== null
            ? $this->resolveStaffAndTodayEntry($query->facilityId, $linkedStaffId, $today, $facility->planningYear)
            : [null, null];
        $linkedStaffDisplayName = $linkedStaffMember?->displayName;
        $activePeriod = $facility->annualSummaryCutoffDate->resolvePeriodForDate($today);
        $ownOvertimeCredits = [];
        $ownOvertimeCreditTotalMinutes = 0;

        if ($linkedStaffId !== null && $this->overtimeCreditRepository !== null) {
            $displayTimezone = new \DateTimeZone('Europe/Berlin');
            $ownStaffName = $linkedStaffDisplayName ?? $query->actor->getDisplayName();
            $ownCreditRecords = $this->overtimeCreditRepository->findByFacility(
                facilityId: $query->facilityId,
                fromDateIso: $activePeriod->startIso(),
                toDateIso: $activePeriod->endIso(),
                staffId: $linkedStaffId,
            );
            foreach ($ownCreditRecords as $creditRecord) {
                if ($creditRecord->isActive()) {
                    $ownOvertimeCreditTotalMinutes += $creditRecord->minutes;
                }
                $ownOvertimeCredits[] = OvertimeCreditItemView::fromRecord(
                    record: $creditRecord,
                    staffDisplayName: $ownStaffName,
                    displayTimezone: $displayTimezone,
                );
            }
        }
        $ownOvertimeCreditTotalFormatted = Minutes::fromInt($ownOvertimeCreditTotalMinutes)->formatSigned();

        if (!$isEnabled || $linkedStaffId === null) {
            return new EmployeeClockDashboardView(
                facilityId: $facility->id->toString(),
                facilityName: $facility->name,
                timeTrackingEnabled: $isEnabled,
                overtimeCalculationSource: $facility->overtimeCalculationSource,
                canClockOwn: $canClockOwn,
                canViewOverview: $canViewOverview,
                hasLinkedStaff: $linkedStaffId !== null,
                linkedStaffId: $linkedStaffId?->toString(),
                linkedStaffDisplayName: $linkedStaffDisplayName,
                todayIso: $todayIso,
                todayLabel: $todayLabel,
                currentServerTimeIso: $now->format(\DateTimeInterface::ATOM),
                todayStatus: PunchSessionStatus::NotStarted,
                todayRecord: null,
                canCheckIn: false,
                canStartBreak: false,
                canEndBreak: false,
                canCheckOut: false,
                pendingConfirmations: [],
                recentRecords: [],
                ownOvertimeCredits: $ownOvertimeCredits,
                ownOvertimeCreditTotalMinutes: $ownOvertimeCreditTotalMinutes,
                ownOvertimeCreditTotalFormatted: $ownOvertimeCreditTotalFormatted,
                ownOvertimeCreditPeriodLabel: $activePeriod->displayLabel,
            );
        }

        $staffLabel = $linkedStaffDisplayName ?? $query->actor->getDisplayName();
        $fromDate = $today->modify('-13 days');

        $recentEntities = $this->timeRecordRepository->findByFacilityAndStaffInRange(
            $query->facilityId,
            $linkedStaffId,
            $fromDate,
            $today,
        );
        $pendingEntities = $this->timeRecordRepository->findPendingOrDisputedForStaff(
            $query->facilityId,
            $linkedStaffId,
        );
        $openPastEntities = $this->timeRecordRepository->findOpenBeforeDateForStaff(
            $query->facilityId,
            $linkedStaffId,
            $today,
        );
        $openPastPunches = [];
        foreach ($openPastEntities as $openEntity) {
            $openSegments = $openEntity->getSegments();
            if ($openSegments === []) {
                continue;
            }
            $firstCheckInFormatted = $openSegments[0]->startAt->format('H:i');
            $openBlockStartFormatted = $firstCheckInFormatted;
            $completedBlocks = [];
            $completedLocations = [];
            foreach ($openSegments as $openSegment) {
                if ($openSegment->endAt === null) {
                    $openBlockStartFormatted = $openSegment->startAt->format('H:i');
                    continue;
                }
                $completedBlocks[] = new ShiftBlockRecord(
                    startHour: (int) $openSegment->startAt->format('H'),
                    startMinute: (int) $openSegment->startAt->format('i'),
                    endHour: (int) $openSegment->endAt->format('H'),
                    endMinute: (int) $openSegment->endAt->format('i'),
                );
                $completedLocations[] = $openSegment->workLocation->value;
            }
            $openStatus = match ($openEntity->getStatus()) {
                PunchSessionStatus::Working => DashboardPunchStatus::Working,
                PunchSessionStatus::OnBreak => DashboardPunchStatus::OnBreak,
                PunchSessionStatus::CheckedOut => DashboardPunchStatus::CheckedOut,
                default => DashboardPunchStatus::NotStarted,
            };
            $openPastPunches[] = new OpenPastTimeRecordSummary(
                recordId: $openEntity->getId(),
                staffId: $openEntity->getStaffId(),
                workDateIso: $openEntity->getWorkDateIso(),
                workDateLabel: $openEntity->getWorkDate()->format('d.m.Y'),
                status: $openStatus,
                firstCheckInFormatted: $firstCheckInFormatted,
                openBlockStartFormatted: $openBlockStartFormatted,
                completedBlocks: $completedBlocks,
                completedBlockWorkLocations: $completedLocations,
            );
        }

        $todayEntity = null;
        $allIds = [];
        foreach ($recentEntities as $entity) {
            $allIds[$entity->getId()] = $entity->getId();
            if ($entity->getWorkDateIso() === $todayIso) {
                $todayEntity = $entity;
            }
        }
        foreach ($pendingEntities as $entity) {
            $allIds[$entity->getId()] = $entity->getId();
        }

        $revisionsByRecordId = $this->revisionRepository->findByTimeRecordIds(array_values($allIds));

        $todayStatus = $todayEntity?->getStatus() ?? PunchSessionStatus::NotStarted;
        $todayView = $todayEntity !== null
            ? $this->formatter->formatRecord(
                record: $todayEntity,
                staffDisplayName: $staffLabel,
                areaId: null,
                areaName: null,
                canEdit: false,
                canRespond: $todayEntity->wasRetroactivelyEdited()
                    && (
                        $todayEntity->getConfirmationStatus() === TimeEntryConfirmationStatus::PendingEmployeeConfirmation
                        || $todayEntity->getConfirmationStatus() === TimeEntryConfirmationStatus::DisputedByEmployee
                    ),
                revisions: $revisionsByRecordId[$todayEntity->getId()] ?? [],
            )
            : null;

        $pendingViews = [];
        foreach ($pendingEntities as $entity) {
            $pendingViews[] = $this->formatter->formatRecord(
                record: $entity,
                staffDisplayName: $staffLabel,
                areaId: null,
                areaName: null,
                canEdit: false,
                canRespond: true,
                revisions: $revisionsByRecordId[$entity->getId()] ?? [],
            );
        }

        $recentViews = [];
        foreach ($recentEntities as $entity) {
            $recentViews[] = $this->formatter->formatRecord(
                record: $entity,
                staffDisplayName: $staffLabel,
                areaId: null,
                areaName: null,
                canEdit: false,
                canRespond: $entity->wasRetroactivelyEdited()
                    && (
                        $entity->getConfirmationStatus() === TimeEntryConfirmationStatus::PendingEmployeeConfirmation
                        || $entity->getConfirmationStatus() === TimeEntryConfirmationStatus::DisputedByEmployee
                    ),
                revisions: $revisionsByRecordId[$entity->getId()] ?? [],
            );
        }

        $canCheckIn = $canClockOwn && ($todayStatus === PunchSessionStatus::NotStarted || $todayStatus === PunchSessionStatus::CheckedOut);
        $canStartBreak = $canClockOwn && $todayStatus === PunchSessionStatus::Working;
        $canEndBreak = $canClockOwn && $todayStatus === PunchSessionStatus::OnBreak;
        $canCheckOut = $canClockOwn && $todayStatus === PunchSessionStatus::Working;

        $plannedShift = $this->plannedShiftLookup?->findForEmployeeOnDate(
            $query->facilityId,
            $linkedStaffId,
            $todayIso,
        );

        $isFlextimeDay = $linkedStaffMember !== null
            && $this->employmentResolver->isFlextimeDayForEmployee($linkedStaffMember, $todayPublishedEntry, $today);
        if ($isFlextimeDay) {
            $plannedShift = null;
        }

        $flextimeDailyTargetMinutes = null;
        $flextimeLabel = null;
        if ($isFlextimeDay) {
            $todayIsoWeek = IsoWeek::fromDate($today);
            $resolvedWeek = $this->employmentResolver->resolveWeeklyTargetForWeek($linkedStaffMember, $todayIsoWeek->monday());
            $todayDayOfWeek = (int) $today->format('N');
            $flextimeDailyTargetMinutes = $resolvedWeek->dailyTargetNetMinutes[$todayDayOfWeek] ?? 0;
            $flextimeLabel = $this->employmentResolver->resolveFlextimeLabelForDay($linkedStaffMember, $todayPublishedEntry, $today);
        }

        $isMinor = $linkedStaffMember !== null && $this->employmentResolver->isMinorOnDate($linkedStaffMember, $today);

        $checkInPrompt = null;
        if ($canCheckIn && $todayStatus === PunchSessionStatus::NotStarted && $plannedShift !== null) {
            $checkInPrompt = $this->choiceEvaluator->evaluateCheckIn(
                plannedShift: $plannedShift,
                physicalCheckIn: $now,
                thresholdMinutes: $facility->punchDeviationPromptThresholdMinutes,
                isFlextimeDay: $isFlextimeDay,
            );
        }

        $checkOutPrompt = null;
        if ($canCheckOut && $todayEntity !== null && $plannedShift !== null) {
            $physicalSegments = $todayEntity->getPhysicalSegments();
            if (count($physicalSegments) === 1) {
                $previousStartChoice = $todayEntity->getBillingStartChoice() !== null
                    ? BillingTimeChoice::tryFrom($todayEntity->getBillingStartChoice())
                    : null;
                $rawBreakMinutes = $todayEntity->getRawStampedBreakMinutes() > 0
                    ? $todayEntity->getRawStampedBreakMinutes()
                    : $todayEntity->getStampedBreakMinutes();

                $checkOutPrompt = $this->choiceEvaluator->evaluateCheckOut(
                    plannedShift: $plannedShift,
                    physicalCheckIn: $physicalSegments[0]->startAt,
                    physicalCheckOut: $now,
                    previousStartChoice: $previousStartChoice,
                    thresholdMinutes: $facility->punchDeviationPromptThresholdMinutes,
                    stampedBreakMinutes: $rawBreakMinutes,
                    isMinor: $isMinor,
                    isFlextimeDay: $isFlextimeDay,
                );
            }
        }

        $todayStatutoryBreakWarningMessage = null;
        if ($todayEntity !== null && $todayEntity->isStatutoryBreakWarningTriggered()) {
            $todayStatutoryBreakWarningMessage = $todayEntity->isSpontaneousOvertimeWithoutBreak()
                ? TrackedWorkTimeCalculator::STATUTORY_BREAK_WARNING_MESSAGE
                : TrackedWorkTimeCalculator::STATUTORY_BREAK_MISSING_WARNING_MESSAGE;
        }

        $linkedStaffAreaName = null;
        if ($linkedStaffMember?->areaId !== null) {
            foreach ($this->facilityDirectory->findAreasByFacilityId($query->facilityId) as $areaSummary) {
                if ($areaSummary->id->equals($linkedStaffMember->areaId)) {
                    $linkedStaffAreaName = $areaSummary->name;
                    break;
                }
            }
        }

        $upcomingScheduleSummary = $this->plannedShiftLookup?->findUpcomingScheduleSummary(
            facilityId: $query->facilityId,
            staffId: $linkedStaffId,
            todayIso: $todayIso,
            isYouth: $isMinor,
            breakCalculationSetting: $facility->breakCalculationSetting,
            areaName: $linkedStaffAreaName,
        );
        $breakMode = match ($facility->breakCalculationSetting) {
            BreakCalculationSetting::MinuteExact => BreakCalculationMode::MinuteExact,
            BreakCalculationSetting::FullDeduction => BreakCalculationMode::FullDeduction,
        };
        $todayPunchState = $todayEntity !== null ? $todayEntity->toPunchState() : PunchState::initial();
        $todayPhysicalPunchState = $todayEntity !== null ? $todayEntity->toPhysicalPunchState() : PunchState::initial();
        $overrideBreak = $todayEntity !== null
            ? ($todayEntity->getRawStampedBreakMinutes() > 0
                ? $todayEntity->getRawStampedBreakMinutes()
                : $todayEntity->getStampedBreakMinutes())
            : null;

        $liveDaySummary = $this->liveDaySummaryCalculator->calculate(
            state: $todayPunchState,
            now: $now,
            isMinor: $isMinor,
            breakMode: $breakMode,
            breakGracePeriodMinutes: $facility->breakGracePeriodMinutes,
            plannedShift: $plannedShift,
            spontaneousOvertimeWithoutBreak: $todayEntity !== null && $todayEntity->isSpontaneousOvertimeWithoutBreak(),
            spontaneousOvertimeReason: $todayEntity?->getSpontaneousOvertimeReason() ?? $todayEntity?->getEarlyStartReason(),
            overrideStampedBreakMinutes: $overrideBreak,
            physicalState: $todayPhysicalPunchState,
            isFlextimeDay: $isFlextimeDay,
            flextimeDailyTargetNetMinutes: $flextimeDailyTargetMinutes,
            flextimeLabel: $flextimeLabel,
        );

        $sameDayBillingBounds = $this->buildSameDayAdjustmentBounds(
            canClockOwn: $canClockOwn,
            todayStatus: $todayStatus,
            billedState: $todayPunchState,
            physicalState: $todayPhysicalPunchState,
            confirmationStatus: $todayEntity?->getConfirmationStatus(),
            now: $now,
        );

        $remoteWorkAllowed = $linkedStaffMember !== null && $linkedStaffMember->remoteWorkAllowed;
        $defaultWorkLocation = $remoteWorkAllowed
            ? $query->actor->getPreferredWorkLocation()
            : WorkLocation::OnSite;
        $kioskAllowRemoteToggle = $remoteWorkAllowed && $query->actor->isKioskRemoteToggleAllowed();
        $hasPendingRemoteWorkRequest = !$remoteWorkAllowed
            && $this->remoteWorkStatusProvider !== null
            && $this->remoteWorkStatusProvider->hasPendingRequest($query->facilityId, $linkedStaffId);

        $dayTimeline = $this->timelineBuilder->build(
            plannedShift: $plannedShift,
            segments: $todayPunchState->segments,
            breaks: $todayPunchState->breaks,
            now: $now,
            isFlextimeDay: $isFlextimeDay,
            flextimeDailyTargetNetMinutes: $flextimeDailyTargetMinutes,
            flextimeLabel: $flextimeLabel,
            creditedNetMinutes: $liveDaySummary->creditedNetMinutes,
            compact: false,
        );
        $compactDayTimeline = $this->timelineBuilder->build(
            plannedShift: $plannedShift,
            segments: $todayPunchState->segments,
            breaks: $todayPunchState->breaks,
            now: $now,
            isFlextimeDay: $isFlextimeDay,
            flextimeDailyTargetNetMinutes: $flextimeDailyTargetMinutes,
            flextimeLabel: $flextimeLabel,
            creditedNetMinutes: $liveDaySummary->creditedNetMinutes,
            compact: true,
        );

        return new EmployeeClockDashboardView(
            facilityId: $facility->id->toString(),
            facilityName: $facility->name,
            timeTrackingEnabled: $isEnabled,
            overtimeCalculationSource: $facility->overtimeCalculationSource,
            canClockOwn: $canClockOwn,
            canViewOverview: $canViewOverview,
            hasLinkedStaff: true,
            linkedStaffId: $linkedStaffId->toString(),
            linkedStaffDisplayName: $staffLabel,
            todayIso: $todayIso,
            todayLabel: $todayLabel,
            currentServerTimeIso: $now->format(\DateTimeInterface::ATOM),
            todayStatus: $todayStatus,
            todayRecord: $todayView,
            canCheckIn: $canCheckIn,
            canStartBreak: $canStartBreak,
            canEndBreak: $canEndBreak,
            canCheckOut: $canCheckOut,
            pendingConfirmations: $pendingViews,
            recentRecords: $recentViews,
            plannedShiftSummary: $plannedShift?->formatSummary() ?? $todayEntity?->getPlannedShiftSummary(),
            checkInPrompt: $checkInPrompt,
            checkOutPrompt: $checkOutPrompt,
            breakGracePeriodMinutes: $facility->breakGracePeriodMinutes,
            todayStatutoryBreakWarningMessage: $todayStatutoryBreakWarningMessage,
            liveDaySummary: $liveDaySummary,
            isMinor: $isMinor,
            breakCalculationSetting: $facility->breakCalculationSetting,
            canAdjustSameDayBilling: $sameDayBillingBounds !== null,
            sameDayBillingBounds: $sameDayBillingBounds,
            upcomingScheduleSummary: $upcomingScheduleSummary,
            ownOvertimeCredits: $ownOvertimeCredits,
            ownOvertimeCreditTotalMinutes: $ownOvertimeCreditTotalMinutes,
            ownOvertimeCreditTotalFormatted: $ownOvertimeCreditTotalFormatted,
            ownOvertimeCreditPeriodLabel: $activePeriod->displayLabel,
            remoteWorkAllowed: $remoteWorkAllowed,
            defaultWorkLocation: $defaultWorkLocation,
            kioskAllowRemoteToggle: $kioskAllowRemoteToggle,
            hasPendingRemoteWorkRequest: $hasPendingRemoteWorkRequest,
            dayTimeline: $dayTimeline,
            compactDayTimeline: $compactDayTimeline,
            openPastPunches: $openPastPunches,
        );
    }

    private function buildSameDayAdjustmentBounds(
        bool $canClockOwn,
        PunchSessionStatus $todayStatus,
        PunchState $billedState,
        PunchState $physicalState,
        ?TimeEntryConfirmationStatus $confirmationStatus,
        \DateTimeImmutable $now,
    ): ?SameDayBillingAdjustmentBoundsView {
        if (!$canClockOwn || $todayStatus === PunchSessionStatus::NotStarted) {
            return null;
        }

        if (
            $confirmationStatus === TimeEntryConfirmationStatus::PendingEmployeeConfirmation
            || $confirmationStatus === TimeEntryConfirmationStatus::DisputedByEmployee
        ) {
            return null;
        }

        if ($billedState->segments === [] || $physicalState->segments === []) {
            return null;
        }

        $firstBilled = $billedState->segments[0];
        $lastBilled = $billedState->segments[count($billedState->segments) - 1];
        $physicalFirstCheckIn = $physicalState->segments[0]->startAt;
        $physicalLastSegment = $physicalState->segments[count($physicalState->segments) - 1];
        $physicalLastCheckOut = $physicalLastSegment->endAt;

        $isCheckedOut = $todayStatus === PunchSessionStatus::CheckedOut
            && !$lastBilled->isOpen()
            && $physicalLastCheckOut !== null;

        $maxStartCandidates = [$isCheckedOut ? $physicalLastCheckOut : $now];
        if (count($billedState->segments) > 1 && $firstBilled->endAt !== null) {
            $maxStartCandidates[] = $firstBilled->endAt;
        }
        foreach ($billedState->breaks as $breakInterval) {
            $maxStartCandidates[] = $breakInterval->startAt;
        }
        $maxStart = min($maxStartCandidates);
        if ($maxStart < $physicalFirstCheckIn) {
            $maxStart = $physicalFirstCheckIn;
        }

        $minEndLabel = null;
        $maxEndLabel = null;
        $currentEndLabel = null;
        $physicalEndLabel = null;

        if ($isCheckedOut && $lastBilled->endAt !== null) {
            $minEndCandidates = [count($billedState->segments) > 1 ? $lastBilled->startAt : $physicalFirstCheckIn];
            foreach ($billedState->breaks as $breakInterval) {
                $minEndCandidates[] = $breakInterval->endAt ?? $breakInterval->startAt;
            }
            $minEnd = max($minEndCandidates);
            if ($minEnd > $physicalLastCheckOut) {
                $minEnd = $physicalLastCheckOut;
            }

            $minEndLabel = $minEnd->format('H:i');
            $maxEndLabel = $physicalLastCheckOut->format('H:i');
            $currentEndLabel = $lastBilled->endAt->format('H:i');
            $physicalEndLabel = $physicalLastCheckOut->format('H:i');
        }

        return new SameDayBillingAdjustmentBoundsView(
            physicalCheckInLabel: $physicalFirstCheckIn->format('H:i'),
            currentBillingStartLabel: $firstBilled->startAt->format('H:i'),
            minStartTime: $physicalFirstCheckIn->format('H:i'),
            maxStartTime: $maxStart->format('H:i'),
            canAdjustEnd: $isCheckedOut,
            physicalCheckOutLabel: $physicalEndLabel,
            currentBillingEndLabel: $currentEndLabel,
            minEndTime: $minEndLabel,
            maxEndTime: $maxEndLabel,
        );
    }

    /**
     * @return array{0: ?StaffMemberRecord, 1: ?DayEntryRecord}
     */
    private function resolveStaffAndTodayEntry(
        FacilityId $facilityId,
        StaffId $staffId,
        \DateTimeImmutable $today,
        int $fallbackYear,
    ): array {
        $isoWeek = IsoWeek::fromDate($today);
        $snapshot = $this->workspaceRepository->load($facilityId, $isoWeek->year);
        if ($snapshot === null && $fallbackYear !== $isoWeek->year) {
            $snapshot = $this->workspaceRepository->load($facilityId, $fallbackYear);
        }

        if ($snapshot === null) {
            return [null, null];
        }

        $staffMember = null;
        foreach ($snapshot->staffMembers as $member) {
            if ($member->id->equals($staffId)) {
                $staffMember = $member;
                break;
            }
        }

        $todayEntry = null;
        $todayDayOfWeek = (int) $today->format('N');
        foreach ($snapshot->weeks as $week) {
            if ($week->weekNumber !== $isoWeek->week) {
                continue;
            }
            $published = $week->publishedAsWeekRecord();
            if ($published === null) {
                break;
            }
            foreach ($published->employeeRows as $row) {
                if ($row->staffId->equals($staffId)) {
                    $todayEntry = $row->days[$todayDayOfWeek] ?? null;
                    break;
                }
            }
            break;
        }

        return [$staffMember, $todayEntry];
    }
}
