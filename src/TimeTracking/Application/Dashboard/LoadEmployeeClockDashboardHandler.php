<?php

declare(strict_types=1);

namespace App\TimeTracking\Application\Dashboard;

use App\Contracts\AbsenceRequests\RemoteWorkRequestStatusProviderInterface;
use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\TimeTracking\PlannedShiftLookupInterface;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\OvertimeCreditRepositoryInterface;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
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
use App\TimeTracking\Domain\OvernightShiftPolicy;
use App\TimeTracking\Domain\PunchSessionStatus;
use App\TimeTracking\Domain\PunchState;
use App\TimeTracking\Domain\RestPeriodEvaluator;
use App\TimeTracking\Domain\TimeEntryConfirmationStatus;
use App\TimeTracking\Domain\TrackedWorkTimeCalculator;
use App\TimeTracking\Infrastructure\Persistence\DoctrineTrackedWorkTimeProvider;
use App\TimeTracking\Infrastructure\Persistence\Entity\TimeRecordEntity;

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
        private OvernightShiftPolicy $overnightPolicy = new OvernightShiftPolicy(),
        private RestPeriodEvaluator $restPeriodEvaluator = new RestPeriodEvaluator(),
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

        $hasTodayPunch = $todayEntity !== null && (
            $todayEntity->getStatus() !== PunchSessionStatus::NotStarted
            || $todayEntity->getSegments() !== []
            || $todayEntity->getPhysicalSegments() !== []
        );

        $openPastPunches = [];
        $checkoutableOpenPastRecordIds = [];
        $overlapBlockedOpenPastRecordIds = [];
        $activeOvernightEntity = null;
        foreach ($openPastEntities as $openEntity) {
            if ($this->overnightPolicy->isActiveOvernightFromIntervals(
                status: $openEntity->getStatus(),
                workDate: $openEntity->getWorkDate(),
                physicalSegments: $openEntity->getPhysicalSegments(),
                billedSegments: $openEntity->getSegments(),
                now: $now,
            )) {
                $activeOvernightEntity = $openEntity;
                continue;
            }

            $openSummary = DoctrineTrackedWorkTimeProvider::toOpenPastSummary($openEntity);
            if ($openSummary !== null) {
                $openPastPunches[] = $openSummary;
                if ($canClockOwn) {
                    $wouldBeExplicitlyClosable = $this->overnightPolicy->canExplicitlyCloseOpenYesterdayFromIntervals(
                        status: $openEntity->getStatus(),
                        workDate: $openEntity->getWorkDate(),
                        physicalSegments: $openEntity->getPhysicalSegments(),
                        billedSegments: $openEntity->getSegments(),
                        now: $now,
                        hasTodayPunch: false,
                    );
                    if ($wouldBeExplicitlyClosable) {
                        if ($hasTodayPunch) {
                            $overlapBlockedOpenPastRecordIds[] = $openEntity->getId();
                        } else {
                            $checkoutableOpenPastRecordIds[] = $openEntity->getId();
                        }
                    }
                }
            }
        }

        if ($activeOvernightEntity !== null) {
            $allIds[$activeOvernightEntity->getId()] = $activeOvernightEntity->getId();
        }

        $revisionsByRecordId = $this->revisionRepository->findByTimeRecordIds(array_values($allIds));

        $isActiveOvernightShift = $activeOvernightEntity !== null;
        $activeEntity = $activeOvernightEntity ?? $todayEntity;
        $activeOvernightBadgeLabel = null;
        if ($activeOvernightEntity !== null) {
            $shiftStartAt = $this->overnightPolicy->resolveShiftStartAt(
                $activeOvernightEntity->getPhysicalSegments(),
                $activeOvernightEntity->getSegments(),
            );
            if ($shiftStartAt !== null) {
                $activeOvernightBadgeLabel = $this->overnightPolicy->formatActiveOvernightBadge(
                    $activeOvernightEntity->getWorkDate(),
                    $shiftStartAt,
                    $now->getTimezone(),
                );
            }
        }

        $todayStatus = $activeEntity?->getStatus() ?? PunchSessionStatus::NotStarted;
        $todayView = $activeEntity !== null
            ? $this->formatter->formatRecord(
                record: $activeEntity,
                staffDisplayName: $staffLabel,
                areaId: null,
                areaName: null,
                canEdit: false,
                canRespond: $activeEntity->wasRetroactivelyEdited()
                    && (
                        $activeEntity->getConfirmationStatus() === TimeEntryConfirmationStatus::PendingEmployeeConfirmation
                        || $activeEntity->getConfirmationStatus() === TimeEntryConfirmationStatus::DisputedByEmployee
                    ),
                revisions: $revisionsByRecordId[$activeEntity->getId()] ?? [],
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

        $activeWorkDate = $activeEntity !== null ? $activeEntity->getWorkDate() : $today;
        $activeWorkDateIso = $activeWorkDate->format('Y-m-d');
        $activePublishedEntry = $todayPublishedEntry;
        if ($isActiveOvernightShift) {
            [, $activePublishedEntry] = $this->resolveStaffAndTodayEntry(
                $query->facilityId,
                $linkedStaffId,
                $activeWorkDate,
                $facility->planningYear,
            );
        }

        $plannedShift = $this->plannedShiftLookup?->findForEmployeeOnDate(
            $query->facilityId,
            $linkedStaffId,
            $activeWorkDateIso,
        );

        $isFlextimeDay = $linkedStaffMember !== null
            && $this->employmentResolver->isFlextimeDayForEmployee($linkedStaffMember, $activePublishedEntry, $activeWorkDate);
        if ($isFlextimeDay) {
            $plannedShift = null;
        }

        $flextimeDailyTargetMinutes = null;
        $flextimeLabel = null;
        $isTimeOnlyProfile = $linkedStaffMember !== null && !$linkedStaffMember->isScheduledInRoster;
        $contractDailyTargetMinutes = null;
        if ($isFlextimeDay || ($isTimeOnlyProfile && $plannedShift === null)) {
            $activeIsoWeek = IsoWeek::fromDate($activeWorkDate);
            $resolvedWeek = $this->employmentResolver->resolveWeeklyTargetForWeek($linkedStaffMember, $activeIsoWeek->monday());
            $activeDayOfWeek = (int) $activeWorkDate->format('N');
            $resolvedDailyTarget = $resolvedWeek->dailyTargetNetMinutes[$activeDayOfWeek] ?? 0;
            if ($isFlextimeDay) {
                $flextimeDailyTargetMinutes = $resolvedDailyTarget;
                $flextimeLabel = $this->employmentResolver->resolveFlextimeLabelForDay($linkedStaffMember, $activePublishedEntry, $activeWorkDate);
            } else {
                $contractDailyTargetMinutes = $resolvedDailyTarget;
            }
        }

        $isMinor = $linkedStaffMember !== null && $this->employmentResolver->isMinorOnDate($linkedStaffMember, $activeWorkDate);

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
        if ($canCheckOut && $plannedShift !== null) {
            $physicalSegments = $activeEntity->getPhysicalSegments();
            if (count($physicalSegments) === 1) {
                $previousStartChoice = $activeEntity->getBillingStartChoice() !== null
                    ? BillingTimeChoice::tryFrom($activeEntity->getBillingStartChoice())
                    : null;
                $rawBreakMinutes = $activeEntity->getRawStampedBreakMinutes() > 0
                    ? $activeEntity->getRawStampedBreakMinutes()
                    : $activeEntity->getStampedBreakMinutes();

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
        if ($activeEntity !== null && $activeEntity->isStatutoryBreakWarningTriggered()) {
            $todayStatutoryBreakWarningMessage = $activeEntity->isSpontaneousOvertimeWithoutBreak()
                ? TrackedWorkTimeCalculator::STATUTORY_BREAK_WARNING_MESSAGE
                : TrackedWorkTimeCalculator::STATUTORY_BREAK_MISSING_WARNING_MESSAGE;
        }

        $restPeriodWarningMessage = $this->resolveRestPeriodWarningMessage(
            facilityId: $query->facilityId,
            staffId: $linkedStaffId,
            activeEntity: $activeEntity,
            recentEntities: $recentEntities,
            isMinor: $isMinor,
            now: $now,
        );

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
        $todayPunchState = $activeEntity !== null ? $activeEntity->toPunchState() : PunchState::initial();
        $todayPhysicalPunchState = $activeEntity !== null ? $activeEntity->toPhysicalPunchState() : PunchState::initial();
        $overrideBreak = $activeEntity !== null
            ? ($activeEntity->getRawStampedBreakMinutes() > 0
                ? $activeEntity->getRawStampedBreakMinutes()
                : $activeEntity->getStampedBreakMinutes())
            : null;

        $liveDaySummary = $this->liveDaySummaryCalculator->calculate(
            state: $todayPunchState,
            now: $now,
            isMinor: $isMinor,
            breakMode: $breakMode,
            breakGracePeriodMinutes: $facility->breakGracePeriodMinutes,
            plannedShift: $plannedShift,
            spontaneousOvertimeWithoutBreak: $activeEntity !== null && $activeEntity->isSpontaneousOvertimeWithoutBreak(),
            spontaneousOvertimeReason: $activeEntity?->getSpontaneousOvertimeReason() ?? $activeEntity?->getEarlyStartReason(),
            overrideStampedBreakMinutes: $overrideBreak,
            physicalState: $todayPhysicalPunchState,
            isFlextimeDay: $isFlextimeDay,
            flextimeDailyTargetNetMinutes: $flextimeDailyTargetMinutes,
            flextimeLabel: $flextimeLabel,
            isTimeOnlyProfile: $isTimeOnlyProfile,
            contractDailyTargetNetMinutes: $contractDailyTargetMinutes,
        );

        $sameDayBillingBounds = $isActiveOvernightShift
            ? null
            : $this->buildSameDayAdjustmentBounds(
                canClockOwn: $canClockOwn,
                todayStatus: $todayStatus,
                billedState: $todayPunchState,
                physicalState: $todayPhysicalPunchState,
                confirmationStatus: $activeEntity?->getConfirmationStatus(),
                now: $now,
            );

        $remoteWorkAllowed = $linkedStaffMember !== null && $linkedStaffMember->remoteWorkAllowed;
        $defaultWorkLocation = (!$query->isKioskRequest && $remoteWorkAllowed)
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
            plannedShiftSummary: $plannedShift?->formatSummary() ?? $activeEntity?->getPlannedShiftSummary(),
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
            isActiveOvernightShift: $isActiveOvernightShift,
            activeOvernightBadgeLabel: $activeOvernightBadgeLabel,
            restPeriodWarningMessage: $restPeriodWarningMessage,
            checkoutableOpenPastRecordIds: $checkoutableOpenPastRecordIds,
            overlapBlockedOpenPastRecordIds: $overlapBlockedOpenPastRecordIds,
        );
    }

    /**
     * @param list<TimeRecordEntity> $recentEntities
     */
    private function resolveRestPeriodWarningMessage(
        FacilityId $facilityId,
        StaffId $staffId,
        ?TimeRecordEntity $activeEntity,
        array $recentEntities,
        bool $isMinor,
        \DateTimeImmutable $now,
    ): ?string {
        // 1. If employee already started a shift today, check elapsed rest since prior shift end.
        if ($activeEntity !== null) {
            $activeStartAt = $this->restPeriodEvaluator->earliestStartAt(
                $activeEntity->getPhysicalSegments(),
                $activeEntity->getSegments(),
            );
            if ($activeStartAt !== null) {
                $latestPriorEnd = null;
                foreach ($recentEntities as $candidate) {
                    if ($candidate->getId() === $activeEntity->getId()) {
                        continue;
                    }
                    $candEnd = $this->restPeriodEvaluator->latestClosedEndAt(
                        $candidate->getPhysicalSegments(),
                        $candidate->getSegments(),
                    );
                    if ($candEnd !== null && $candEnd <= $activeStartAt && ($latestPriorEnd === null || $candEnd > $latestPriorEnd)) {
                        $latestPriorEnd = $candEnd;
                    }
                }
                $violation = $this->restPeriodEvaluator->evaluate(
                    previousEndAt: $latestPriorEnd,
                    nextStartAt: $activeStartAt,
                    isMinor: $isMinor,
                    context: RestPeriodEvaluator::CONTEXT_CHECK_IN,
                );
                if ($violation !== null) {
                    return $violation->message;
                }
            }
        }

        // 2. Check latest closed shift (e.g. overnight checkout at 04:30) against next published planned shift.
        if ($this->plannedShiftLookup === null) {
            return null;
        }

        $latestClosedEnd = null;
        foreach ($recentEntities as $candidate) {
            if ($candidate->getStatus() !== PunchSessionStatus::CheckedOut) {
                continue;
            }
            $candEnd = $this->restPeriodEvaluator->latestClosedEndAt(
                $candidate->getPhysicalSegments(),
                $candidate->getSegments(),
            );
            if ($candEnd !== null && ($latestClosedEnd === null || $candEnd > $latestClosedEnd)) {
                $latestClosedEnd = $candEnd;
            }
        }

        if ($latestClosedEnd === null) {
            return null;
        }

        $tz = new \DateTimeZone(OvernightShiftPolicy::DEFAULT_TIMEZONE);
        $endLocal = $latestClosedEnd->setTimezone($tz);
        $nowLocal = $now->setTimezone($tz);
        // Only warn for recent checkouts (within last 24h)
        if ($nowLocal->getTimestamp() - $endLocal->getTimestamp() > 86400) {
            return null;
        }

        $candidateDates = [
            $endLocal->format('Y-m-d'),
            $endLocal->modify('+1 day')->format('Y-m-d'),
        ];

        foreach ($candidateDates as $candidateIso) {
            $nextShift = $this->plannedShiftLookup->findForEmployeeOnDate($facilityId, $staffId, $candidateIso);
            if ($nextShift === null) {
                continue;
            }
            $nextStart = $nextShift->plannedStartDateTime($tz);
            if ($nextStart <= $endLocal) {
                continue;
            }
            $violation = $this->restPeriodEvaluator->evaluate(
                previousEndAt: $endLocal,
                nextStartAt: $nextStart,
                isMinor: $isMinor,
                context: RestPeriodEvaluator::CONTEXT_PLANNED_SHIFT,
            );
            if ($violation !== null) {
                return $violation->message;
            }
            break;
        }

        return null;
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
