<?php

declare(strict_types=1);

namespace App\Reporting\Application\EmployeeTimesheet;

use App\Contracts\Facility\CarrierDirectoryInterface;
use App\Contracts\Facility\CarrierSummary;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilitySummary;
use App\Contracts\Facility\OvertimeCalculationSource;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\TimeTracking\OpenPastTimeRecordSummary;
use App\Contracts\TimeTracking\TrackedWorkTimeProviderInterface;
use App\Contracts\Workspace\MultiYearWorkspaceCatalogInterface;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\Reporting\Application\Port\TimesheetSignatureRepositoryInterface;
use App\Reporting\Application\Projection\AnnualWorkspaceProjectionService;
use App\Reporting\Application\Projection\EmployeeAnnualProjection;
use App\Reporting\Application\Projection\MultiYearReportingWorkspaceResolver;
use App\Reporting\Application\Projection\ProjectedDay;
use App\Reporting\Application\ReportingAccessDeniedException;
use App\Reporting\Application\ReportingFacilityNotFoundException;
use App\Reporting\Application\ReportingStaffNotFoundException;
use App\Reporting\Application\Security\ReportingAccessPolicy;
use App\Reporting\Application\Security\TimesheetSignatureVisibilityPolicy;
use App\Reporting\Application\Signature\TimesheetSignatureSummaryView;
use App\Reporting\Application\Signature\TimesheetSnapshotHasher;
use App\Reporting\Domain\TimesheetSignatureMode;
use App\Reporting\Domain\TimesheetSignatureStatus;
use App\Reporting\Infrastructure\Persistence\Entity\TimesheetSignatureEntity;
use App\Reporting\Infrastructure\Storage\SignatureStorageService;
use App\SharedKernel\Domain\AnnualSummaryPeriod;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\IsoWeek;
use App\SharedKernel\Domain\Minutes;
use App\SharedKernel\Domain\StaffId;
use App\ShiftPlanning\Domain\AbsenceCodeCatalog;

final readonly class BuildEmployeeTimesheetHandler
{
    public const string TITLE_ACTIVE = 'Dienstplan';
    public const string TITLE_COMPLETED = 'Arbeitszeiterfassung';
    public const string VERIFICATION_STATEMENT = 'Mit meiner Unterschrift versichere ich, dass ich alle Zeiten auf Richtigkeit geprueft habe.';

    /** @var array<int, string> */
    private const array MONTH_NAMES = [
        1 => 'Januar',
        2 => 'Februar',
        3 => 'Maerz',
        4 => 'April',
        5 => 'Mai',
        6 => 'Juni',
        7 => 'Juli',
        8 => 'August',
        9 => 'September',
        10 => 'Oktober',
        11 => 'November',
        12 => 'Dezember',
    ];

    /** @var array<int, string> */
    private const array WEEKDAY_SHORT = [
        1 => 'Mo',
        2 => 'Di',
        3 => 'Mi',
        4 => 'Do',
        5 => 'Fr',
        6 => 'Sa',
        7 => 'So',
    ];

    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private PlanningWorkspaceRepositoryInterface $workspaceRepository,
        private ClockInterface $clock,
        private AnnualWorkspaceProjectionService $projectionService = new AnnualWorkspaceProjectionService(),
        private ReportingAccessPolicy $accessPolicy = new ReportingAccessPolicy(),
        private ?MultiYearWorkspaceCatalogInterface $workspaceCatalog = null,
        private ?TrackedWorkTimeProviderInterface $trackedWorkTimeProvider = null,
        private ?TimesheetSignatureRepositoryInterface $signatureRepository = null,
        private ?CarrierDirectoryInterface $carrierDirectory = null,
        private TimesheetSnapshotHasher $snapshotHasher = new TimesheetSnapshotHasher(),
        private ?TimesheetSignatureVisibilityPolicy $signatureVisibilityPolicy = null,
        private ?SignatureStorageService $signatureStorage = null,
    ) {
    }

    public function handle(BuildEmployeeTimesheetQuery $query): EmployeeTimesheetView
    {
        if ($query->year < WorkspaceSnapshot::MIN_PLANNING_YEAR || $query->year > WorkspaceSnapshot::MAX_PLANNING_YEAR) {
            throw new \InvalidArgumentException(sprintf('Planungsjahr muss zwischen %d und %d liegen, erhalten: %d.', WorkspaceSnapshot::MIN_PLANNING_YEAR, WorkspaceSnapshot::MAX_PLANNING_YEAR, $query->year));
        }

        $facility = $this->facilityDirectory->findSummaryById($query->facilityId);
        if (!$this->accessPolicy->canViewTimesheet($query->actor, $query->facilityId, $query->staffId, $facility?->carrierId)) {
            throw new ReportingAccessDeniedException('Kein Zugriff auf diese Zeiterfassung.');
        }

        if ($facility === null) {
            throw ReportingFacilityNotFoundException::forId($query->facilityId);
        }

        $today = $this->clock->today()->setTime(0, 0, 0);
        $firstDayOfMonth = new \DateTimeImmutable(sprintf('%04d-%02d-01 00:00:00', $query->year, $query->month), $today->getTimezone());
        $firstDayOfNextMonth = $firstDayOfMonth->modify('+1 month');
        $isCompletedMonth = $today >= $firstDayOfNextMonth;

        $previousMonthDate = $firstDayOfMonth->modify('-1 month');
        $nextMonthDate = $firstDayOfNextMonth;

        $useTrackedTime = $facility->timeTrackingEnabled;
        $effectiveSource = $useTrackedTime
            ? OvertimeCalculationSource::TrackedTime
            : OvertimeCalculationSource::Schedule;

        $areas = $this->facilityDirectory->findAreasByFacilityId($query->facilityId);
        $period = $facility->annualSummaryCutoffDate->resolvePeriodForDate($firstDayOfMonth);
        $resolver = new MultiYearReportingWorkspaceResolver($this->workspaceRepository, $this->workspaceCatalog);
        $availableYears = $resolver->buildAvailableYears($facility, $query->year, (int) $today->format('Y'));
        $resolved = $resolver->resolveForPeriod($facility, $areas, $period);

        if ($resolved === null) {
            return new EmployeeTimesheetView(
                facilityId: $facility->id->toString(),
                facilityName: $facility->name,
                workspaceLoaded: false,
                isDirty: false,
                staffId: $query->staffId->toString(),
                staffDisplayName: '',
                personnelNumber: null,
                areaName: null,
                year: $query->year,
                month: $query->month,
                monthName: self::MONTH_NAMES[$query->month],
                isCompletedMonth: $isCompletedMonth,
                documentTitle: $isCompletedMonth ? self::TITLE_COMPLETED : self::TITLE_ACTIVE,
                referenceDateIso: $today->format('Y-m-d'),
                carryoverFromPreviousMonthMinutes: 0,
                carryoverFromPreviousMonthFormatted: '00:00',
                carryoverFromPreviousMonthDecimal: 0.0,
                closingOvertimeMinutes: null,
                closingOvertimeFormatted: null,
                closingOvertimeDecimal: null,
                showSignatures: false,
                verificationStatement: null,
                totalTargetMinutes: 0,
                totalTargetFormatted: '00:00',
                totalTargetDecimal: 0.0,
                totalNetMinutes: 0,
                totalNetFormatted: '00:00',
                totalNetDecimal: 0.0,
                totalBreakMinutes: 0,
                canEditRemarks: $this->accessPolicy->canEditTimesheetRemarks($query->actor, $query->facilityId, $facility->carrierId),
                days: [],
                selectableStaff: [],
                previousYear: (int) $previousMonthDate->format('Y'),
                previousMonth: (int) $previousMonthDate->format('n'),
                nextYear: (int) $nextMonthDate->format('Y'),
                nextMonth: (int) $nextMonthDate->format('n'),
                overtimeCalculationSource: $effectiveSource,
                usesTrackedTime: $useTrackedTime,
                availableYears: $availableYears,
            );
        }

        $snapshot = $resolved['primarySnapshot'];
        $isDirty = $resolved['isDirty'];
        $canViewAllStaff = $this->accessPolicy->canViewSensitiveReports($query->actor, $query->facilityId, $facility->carrierId);
        // Completed months always project strictly from released snapshots across ALL roles
        // so EES hashing & verification are 100% actor-independent.
        $publishedOnly = $isCompletedMonth || !$canViewAllStaff;
        $hasUnpublishedDraftsInMonth = $isCompletedMonth
            && $canViewAllStaff
            && self::hasUnpublishedDraftsForMonth($resolved['snapshotsByYear'], $query->year, $query->month);
        $scheduleCodeCatalog = $facility->effectiveScheduleCodeCatalog($snapshot->scheduleCodeTemplates);
        $activeCatalog = AbsenceCodeCatalog::withScheduleCodeCatalog($scheduleCodeCatalog);
        $openByFacility = ($useTrackedTime && $this->trackedWorkTimeProvider !== null)
            ? $this->trackedWorkTimeProvider->findOpenBeforeDateForFacility($facility->id, $today, $this->clock->now())
            : [];
        /** @var array<string, array<string, true>> $openPastPunchDatesByStaff */
        $openPastPunchDatesByStaff = [];
        foreach ($openByFacility as $staffIdKey => $openDatesMap) {
            foreach ($openDatesMap as $openIsoDate => $_openSummary) {
                $openPastPunchDatesByStaff[$staffIdKey][$openIsoDate] = true;
            }
        }

        $projection = $this->projectionService->projectPeriod(
            period: $period,
            primarySnapshot: $snapshot,
            snapshotsByYear: $resolved['snapshotsByYear'],
            areasOverride: $areas,
            useTrackedTime: $useTrackedTime,
            publishedOnly: $publishedOnly,
            scheduleCodeCatalog: $scheduleCodeCatalog,
            timeTrackingEnabled: $facility->timeTrackingEnabled,
            timeTrackingEnabledFrom: $facility->timeTrackingEnabledFrom,
            today: $today,
            openPastPunchDatesByStaff: $openPastPunchDatesByStaff,
        );

        $employee = $projection->findEmployee($query->staffId);
        if ($employee === null) {
            throw ReportingStaffNotFoundException::forId($query->staffId);
        }

        $selectableStaff = [];
        foreach ($snapshot->staffMembers as $member) {
            if ($canViewAllStaff || $member->id->equals($query->staffId)) {
                $selectableStaff[] = [
                    'id' => $member->id->toString(),
                    'displayName' => $member->displayName,
                ];
            }
        }
        usort(
            $selectableStaff,
            static fn (array $a, array $b): int => strnatcasecmp($a['displayName'], $b['displayName']),
        );

        $openPastPunchesByDate = $openByFacility[$employee->staff->id->toString()] ?? [];

        return $this->buildEmployeeView(
            facility: $facility,
            employee: $employee,
            period: $period,
            year: $query->year,
            month: $query->month,
            today: $today,
            isDirty: $isDirty,
            useTrackedTime: $useTrackedTime,
            actor: $query->actor,
            activeCatalog: $activeCatalog,
            selectableStaff: $selectableStaff,
            availableYears: $availableYears,
            openPastPunchesByDate: $openPastPunchesByDate,
            includeSignatureImageDataUri: $query->includeSignatureImageDataUri,
            hasUnpublishedDraftsInMonth: $hasUnpublishedDraftsInMonth,
        );
    }

    /**
     * Builds a single employee's monthly timesheet from an already computed annual projection.
     * Reused by both single-employee timesheet and bulk monthly timesheet handlers.
     *
     * @param list<array{id: string, displayName: string}> $selectableStaff
     * @param list<int>                                    $availableYears
     * @param array<string, OpenPastTimeRecordSummary>     $openPastPunchesByDate
     */
    public function buildEmployeeView(
        FacilitySummary $facility,
        EmployeeAnnualProjection $employee,
        AnnualSummaryPeriod $period,
        int $year,
        int $month,
        \DateTimeImmutable $today,
        bool $isDirty,
        bool $useTrackedTime,
        AuthenticatedActorInterface $actor,
        AbsenceCodeCatalog $activeCatalog,
        array $selectableStaff = [],
        array $availableYears = [],
        array $openPastPunchesByDate = [],
        ?TimesheetSignatureEntity $activeSignatureOverride = null,
        bool $hasActiveSignatureOverride = false,
        ?CarrierSummary $carrierOverride = null,
        bool $hasCarrierOverride = false,
        bool $includeSignatureImageDataUri = false,
        bool $hasUnpublishedDraftsInMonth = false,
    ): EmployeeTimesheetView {
        $firstDayOfMonth = new \DateTimeImmutable(sprintf('%04d-%02d-01 00:00:00', $year, $month), $today->getTimezone());
        $firstDayOfNextMonth = $firstDayOfMonth->modify('+1 month');
        $isCompletedMonth = $today >= $firstDayOfNextMonth;
        $previousMonthDate = $firstDayOfMonth->modify('-1 month');
        $nextMonthDate = $firstDayOfNextMonth;
        $effectiveSource = $useTrackedTime
            ? OvertimeCalculationSource::TrackedTime
            : OvertimeCalculationSource::Schedule;

        // Compute carryover from the start of the active annual period (including any leading days
        // of the period's first ISO week before periodStartIso, e.g. 2025-12-29..31 in 2026-W01 or
        // 2030-07-29..31 in 2030-W31) up to the end of (month - 1).
        $periodStartIso = $period->startIso();
        $periodEndIso = $period->endIso();
        $monthStartIso = $firstDayOfMonth->format('Y-m-d');
        $nextMonthStartIso = $firstDayOfNextMonth->format('Y-m-d');
        $carryoverMinutes = $employee->staff->overtimeCarryoverMinutes;

        foreach ($employee->daysByIsoDate as $isoDate => $projectedDay) {
            if ($isoDate >= $monthStartIso) {
                break;
            }

            $carryoverMinutes += $projectedDay->dailyDelta->toInt();
        }

        $displayTimezone = new \DateTimeZone('Europe/Berlin');
        /** @var array<string, int> $activeCreditMinutesByDate */
        $activeCreditMinutesByDate = [];
        /** @var array<string, list<array{formatted: string, reason: string}>> $activeCreditsByDate */
        $activeCreditsByDate = [];
        /** @var list<TimesheetOvertimeCreditView> $monthCreditViews */
        $monthCreditViews = [];
        $totalOvertimeCreditMinutes = 0;

        foreach ($employee->overtimeCredits as $credit) {
            if ($credit->creditDate >= $periodStartIso && $credit->creditDate < $monthStartIso) {
                $carryoverMinutes += $credit->effectiveMinutes();
                continue;
            }

            if ($credit->creditDate < $monthStartIso || $credit->creditDate >= $nextMonthStartIso) {
                continue;
            }

            $creditMinutes = Minutes::fromInt($credit->minutes);
            if ($credit->isActive()) {
                $activeCreditMinutesByDate[$credit->creditDate] = ($activeCreditMinutesByDate[$credit->creditDate] ?? 0) + $credit->minutes;
                $activeCreditsByDate[$credit->creditDate][] = [
                    'formatted' => $creditMinutes->formatSigned(),
                    'reason' => $credit->reason,
                ];
                $totalOvertimeCreditMinutes += $credit->minutes;
            }

            $monthCreditViews[] = new TimesheetOvertimeCreditView(
                id: $credit->id,
                creditDateIso: $credit->creditDate,
                creditDateLabel: $credit->creditDateGerman(),
                minutes: $credit->minutes,
                formattedSignedDuration: $creditMinutes->formatSigned(),
                decimalHours: $creditMinutes->toDecimalHours(2),
                reason: $credit->reason,
                grantedByName: $credit->grantedByName,
                grantedAtFormatted: $credit->grantedAt->setTimezone($displayTimezone)->format('d.m.Y H:i'),
                isActive: $credit->isActive(),
                revokedAtFormatted: $credit->revokedAt?->setTimezone($displayTimezone)->format('d.m.Y H:i'),
                revokedByName: $credit->revokedByName,
                revocationReason: $credit->revocationReason,
            );
        }

        $carryover = Minutes::fromInt($carryoverMinutes);
        $runningMinutes = $carryoverMinutes;
        $latestVisibleRunningMinutes = $carryoverMinutes;

        $daysInMonth = (int) $firstDayOfMonth->format('t');
        $todayIso = $today->format('Y-m-d');
        $isOwnTimesheet = $this->accessPolicy->isOwnStaff($actor, $employee->staff->id);
        $canEditEmployeeRemarks = $isOwnTimesheet
            && $this->accessPolicy->canEditEmployeeOwnTimesheetRemarks($actor, $facility->id, $employee->staff->id, $facility->carrierId);

        $totalTargetMinutes = 0;
        $totalNetMinutes = 0;
        $totalDeltaMinutes = 0;
        $totalBreakMinutes = 0;
        $openPastPunchCount = 0;

        /** @var list<TimesheetDayView> $dayViews */
        $dayViews = [];

        for ($dayOfMonth = 1; $dayOfMonth <= $daysInMonth; ++$dayOfMonth) {
            $date = new \DateTimeImmutable(sprintf('%04d-%02d-%02d 00:00:00', $year, $month, $dayOfMonth), $today->getTimezone());
            $isoDate = $date->format('Y-m-d');
            $dayOfWeek = (int) $date->format('N');
            $isWeekend = $dayOfWeek >= 6;
            $isFuture = $isoDate > $todayIso;

            $projected = $employee->daysByIsoDate[$isoDate] ?? null;
            $openPastPunch = ($isoDate < $todayIso) ? ($openPastPunchesByDate[$isoDate] ?? null) : null;
            $dayCreditMinutes = $activeCreditMinutesByDate[$isoDate] ?? 0;
            $dayCredits = $activeCreditsByDate[$isoDate] ?? [];

            $isActiveDay = $projected !== null ? $projected->isActiveDay : true;
            $inactiveReason = $projected?->inactiveReason;
            $isUnpunchedPastWorkday = $openPastPunch === null && $projected !== null && $projected->isUnpunchedPastWorkday;
            $rowTint = $openPastPunch !== null
                ? 'open_punch'
                : ($isUnpunchedPastWorkday ? 'unpunched' : $this->resolveRowTint($projected, $isActiveDay, $activeCatalog));
            $hasWeekendActivity = $isActiveDay
                && (
                    $dayCreditMinutes !== 0
                    || $openPastPunch !== null
                    || (
                        $projected !== null
                        && (
                            $projected->hasAnyEntry
                            || $projected->trackedTimeUsed
                            || $projected->timesheetRemarkOverride !== null
                            || $projected->employeeTimesheetNote !== null
                        )
                    )
                );

            if (!$isActiveDay) {
                $runningMinutes += $dayCreditMinutes;
                $hideFutureDeltas = !$isCompletedMonth && $isFuture;
                if (!$hideFutureDeltas) {
                    $latestVisibleRunningMinutes = $runningMinutes;
                }
                $inactiveRunning = ($dayCreditMinutes !== 0 && !$hideFutureDeltas)
                    ? Minutes::fromInt($runningMinutes)
                    : null;

                $dayViews[] = new TimesheetDayView(
                    dayOfMonth: $dayOfMonth,
                    isoDate: $isoDate,
                    dateLabel: $date->format('d.m.Y'),
                    weekdayShort: self::WEEKDAY_SHORT[$dayOfWeek],
                    isWeekend: $isWeekend,
                    isFuture: $isFuture,
                    hasEntry: $dayCreditMinutes !== 0,
                    block1Start: null,
                    block1End: null,
                    block2Start: null,
                    block2End: null,
                    breakMinutes: null,
                    weeklyHoursReference: null,
                    targetMinutes: null,
                    targetFormatted: null,
                    targetDecimal: null,
                    netMinutes: null,
                    netFormatted: null,
                    netDecimal: null,
                    dailyDeltaMinutes: null,
                    dailyDeltaFormatted: null,
                    runningOvertimeMinutes: $inactiveRunning?->toInt(),
                    runningOvertimeFormatted: $inactiveRunning?->formatSigned(),
                    runningOvertimeDecimal: $inactiveRunning?->toDecimalHours(2),
                    remark: $inactiveReason ?? 'Nicht beschaeftigt',
                    remarkOverride: $projected->timesheetRemarkOverride,
                    expandedScheduleNote: '',
                    manualCorrectionDecimal: null,
                    manualCorrectionMinutes: 0,
                    isActiveDay: false,
                    inactiveReason: $inactiveReason ?? 'Nicht beschaeftigt',
                    rowTint: 'inactive',
                    dayCredits: $dayCredits,
                );
                continue;
            }

            if ($isWeekend && !$hasWeekendActivity) {
                $runningMinutes += $dayCreditMinutes;
                if ($isCompletedMonth || !$isFuture) {
                    $latestVisibleRunningMinutes = $runningMinutes;
                }
                $dayViews[] = new TimesheetDayView(
                    dayOfMonth: $dayOfMonth,
                    isoDate: $isoDate,
                    dateLabel: $date->format('d.m.Y'),
                    weekdayShort: self::WEEKDAY_SHORT[$dayOfWeek],
                    isWeekend: true,
                    isFuture: $isFuture,
                    hasEntry: false,
                    block1Start: null,
                    block1End: null,
                    block2Start: null,
                    block2End: null,
                    breakMinutes: null,
                    weeklyHoursReference: null,
                    targetMinutes: null,
                    targetFormatted: null,
                    targetDecimal: null,
                    netMinutes: null,
                    netFormatted: null,
                    netDecimal: null,
                    dailyDeltaMinutes: null,
                    dailyDeltaFormatted: null,
                    runningOvertimeMinutes: null,
                    runningOvertimeFormatted: null,
                    runningOvertimeDecimal: null,
                    remark: '',
                    remarkOverride: null,
                    expandedScheduleNote: '',
                    manualCorrectionDecimal: null,
                    manualCorrectionMinutes: 0,
                    isActiveDay: true,
                    inactiveReason: null,
                    rowTint: 'normal',
                );
                continue;
            }

            $hasEntry = ($projected !== null && $projected->hasAnyEntry) || $hasWeekendActivity;
            $breakMinutes = $openPastPunch !== null
                ? $openPastPunch->stampedBreakMinutes
                : ($projected !== null ? $projected->breakMinutes : 0);
            $weeklyHoursRef = $projected !== null ? $projected->weeklyHoursReference : $employee->staff->weeklyHours;
            $target = $projected !== null ? $projected->effectiveDailyTarget : Minutes::zero();
            $net = $projected !== null ? $projected->netTime : Minutes::zero();
            $delta = $projected !== null ? $projected->dailyDelta : Minutes::zero();
            $manualCorrection = $projected !== null ? $projected->manualCorrectionTime : Minutes::zero();

            $runningMinutes += $delta->toInt() + $dayCreditMinutes;
            $running = Minutes::fromInt($runningMinutes);

            $isAdjacentBoundaryInfoDay = $projected !== null
                && $projected->isAdjacentPeriodBoundaryDay
                && $target->isZero()
                && $delta->isZero();

            $totalTargetMinutes += $target->toInt();
            if (!$isAdjacentBoundaryInfoDay) {
                $totalNetMinutes += $net->toInt();
                $totalBreakMinutes += $breakMinutes;
            }
            $totalDeltaMinutes += $delta->toInt();

            $hideFutureDeltas = !$isCompletedMonth && $isFuture;
            if (!$hideFutureDeltas) {
                $latestVisibleRunningMinutes = $runningMinutes;
            }

            if ($openPastPunch !== null) {
                ++$openPastPunchCount;
            }

            $additionalBlocks = [];
            if ($projected !== null) {
                foreach ($projected->additionalBlocks as $extraBlock) {
                    $startStr = $this->formatStart($extraBlock) ?? '';
                    $endStr = $this->formatEnd($extraBlock) ?? '';
                    $additionalBlocks[] = [
                        'start' => $startStr,
                        'end' => $endStr,
                        'label' => $startStr.'-'.$endStr,
                    ];
                }
            }

            $workBlocks = $this->buildWorkBlocks($projected, $openPastPunch);
            $breakTimeRanges = $this->formatBreakBlocks(
                $openPastPunch !== null
                    ? $openPastPunch->breakBlocks
                    : ($projected !== null ? $projected->trackedBreakBlocks : []),
            );
            $isAutoBreak = $breakMinutes > 0 && $breakTimeRanges === [] && ($projected === null || !$projected->trackedTimeUsed);

            $dayViews[] = new TimesheetDayView(
                dayOfMonth: $dayOfMonth,
                isoDate: $isoDate,
                dateLabel: $date->format('d.m.Y'),
                weekdayShort: self::WEEKDAY_SHORT[$dayOfWeek],
                isWeekend: $isWeekend,
                isFuture: $isFuture,
                hasEntry: $hasEntry,
                block1Start: $this->formatStart($projected?->block1),
                block1End: $this->formatEnd($projected?->block1),
                block2Start: $this->formatStart($projected?->block2),
                block2End: $this->formatEnd($projected?->block2),
                breakMinutes: $breakMinutes,
                weeklyHoursReference: $weeklyHoursRef,
                targetMinutes: $target->toInt(),
                targetFormatted: $target->format(),
                targetDecimal: $target->toDecimalHours(2),
                netMinutes: $net->toInt(),
                netFormatted: $net->format(),
                netDecimal: $net->toDecimalHours(2),
                dailyDeltaMinutes: $hideFutureDeltas ? null : $delta->toInt(),
                dailyDeltaFormatted: $hideFutureDeltas ? null : $delta->formatSigned(),
                runningOvertimeMinutes: $hideFutureDeltas ? null : $running->toInt(),
                runningOvertimeFormatted: $hideFutureDeltas ? null : $running->formatSigned(),
                runningOvertimeDecimal: $hideFutureDeltas ? null : $running->toDecimalHours(2),
                remark: $projected !== null ? $projected->resolvedTimesheetRemark : '',
                remarkOverride: $projected?->timesheetRemarkOverride,
                expandedScheduleNote: $projected !== null ? $projected->expandedScheduleNote : '',
                manualCorrectionDecimal: $manualCorrection->isZero() ? null : $manualCorrection->toDecimalHours(2),
                manualCorrectionMinutes: $manualCorrection->toInt(),
                trackedTimeUsed: $projected !== null && $projected->trackedTimeUsed,
                wasRetroactivelyEdited: $projected !== null && $projected->wasRetroactivelyEdited,
                trackedConfirmationStatus: $projected?->trackedConfirmationStatus,
                actualCorrectionUsed: $projected !== null && $projected->actualCorrectionUsed,
                plannedShiftLabel: $projected?->plannedShiftLabel,
                actualCorrectionReason: $projected?->actualCorrectionReason,
                physicalPresenceLabel: $projected?->physicalPresenceLabel,
                spontaneousOvertimeReason: $projected?->spontaneousOvertimeReason,
                additionalBlocks: $additionalBlocks,
                employeeNote: $projected?->employeeTimesheetNote,
                canEditEmployeeRemarks: $canEditEmployeeRemarks,
                hasRemoteWork: $projected !== null && $projected->hasRemoteWork,
                remoteWorkMinutes: $projected !== null ? $projected->remoteWorkMinutes : 0,
                isActiveDay: true,
                inactiveReason: null,
                rowTint: $rowTint,
                workBlocks: $workBlocks,
                breakTimeRanges: $breakTimeRanges,
                isAutoBreak: $isAutoBreak,
                manualCorrectionFormatted: $manualCorrection->isZero() ? null : $manualCorrection->formatSigned(),
                dayCredits: $dayCredits,
                hasOpenPastPunch: $openPastPunch !== null,
                openPastPunchStartLabel: $openPastPunch?->openBlockStartFormatted,
                isUnpunchedPastWorkday: $isUnpunchedPastWorkday,
                continuesNextDay: $projected !== null && $projected->continuesNextDay,
                continuesFromPreviousDay: $projected !== null && $projected->continuesFromPreviousDay,
                isAdjacentPeriodBoundaryDay: $projected !== null && $projected->isAdjacentPeriodBoundaryDay,
            );
        }

        // On the final month of the annual period (e.g. Dec 2026 or Jul 2031 for a 31.07. cutoff),
        // fold any trailing days of the period's last ISO week after periodEndIso (e.g. 2027-01-01
        // in 2026-W53) so closingOvertime matches AnnualSummary::endOvertimeBalance identically.
        $tailBoundaryDeltaMinutes = 0;
        $tailBoundaryIsoWeekLabel = null;
        if ($nextMonthStartIso > $periodEndIso) {
            foreach ($employee->daysByIsoDate as $isoDate => $projectedDay) {
                if ($isoDate <= $periodEndIso) {
                    continue;
                }

                $tailDelta = $projectedDay->dailyDelta->toInt();
                if ($tailDelta !== 0) {
                    $tailBoundaryDeltaMinutes += $tailDelta;
                    $runningMinutes += $tailDelta;
                    if ($isCompletedMonth) {
                        $latestVisibleRunningMinutes = $runningMinutes;
                    }
                    if ($tailBoundaryIsoWeekLabel === null) {
                        $tailDate = \DateTimeImmutable::createFromFormat('!Y-m-d', $isoDate, new \DateTimeZone('UTC'));
                        if ($tailDate !== false) {
                            $tailBoundaryIsoWeekLabel = IsoWeek::fromDate($tailDate)->format();
                        }
                    }
                }
            }
        }

        $closingOvertime = Minutes::fromInt($runningMinutes);
        $latestVisibleRunning = Minutes::fromInt($latestVisibleRunningMinutes);
        $totalTarget = Minutes::fromInt($totalTargetMinutes);
        $totalNet = Minutes::fromInt($totalNetMinutes);
        $totalDelta = Minutes::fromInt($totalDeltaMinutes);
        $totalOvertimeCredit = Minutes::fromInt($totalOvertimeCreditMinutes);
        $printDensity = $this->resolvePrintDensity($dayViews, $monthCreditViews);

        $baseView = new EmployeeTimesheetView(
            facilityId: $facility->id->toString(),
            facilityName: $facility->name,
            workspaceLoaded: true,
            isDirty: $isDirty,
            staffId: $employee->staff->id->toString(),
            staffDisplayName: $employee->staff->displayName,
            personnelNumber: $employee->staff->personnelNumber,
            areaName: $employee->areaName,
            year: $year,
            month: $month,
            monthName: self::MONTH_NAMES[$month],
            isCompletedMonth: $isCompletedMonth,
            documentTitle: $isCompletedMonth ? self::TITLE_COMPLETED : self::TITLE_ACTIVE,
            referenceDateIso: $todayIso,
            carryoverFromPreviousMonthMinutes: $carryover->toInt(),
            carryoverFromPreviousMonthFormatted: $carryover->formatSigned(),
            carryoverFromPreviousMonthDecimal: $carryover->toDecimalHours(2),
            closingOvertimeMinutes: $isCompletedMonth ? $closingOvertime->toInt() : null,
            closingOvertimeFormatted: $isCompletedMonth ? $closingOvertime->formatSigned() : null,
            closingOvertimeDecimal: $isCompletedMonth ? $closingOvertime->toDecimalHours(2) : null,
            showSignatures: $isCompletedMonth,
            verificationStatement: $isCompletedMonth ? self::VERIFICATION_STATEMENT : null,
            totalTargetMinutes: $totalTarget->toInt(),
            totalTargetFormatted: $totalTarget->format(),
            totalTargetDecimal: $totalTarget->toDecimalHours(2),
            totalNetMinutes: $totalNet->toInt(),
            totalNetFormatted: $totalNet->format(),
            totalNetDecimal: $totalNet->toDecimalHours(2),
            totalBreakMinutes: $totalBreakMinutes,
            canEditRemarks: $this->accessPolicy->canEditTimesheetRemarks($actor, $facility->id, $facility->carrierId),
            days: $dayViews,
            selectableStaff: $selectableStaff,
            previousYear: (int) $previousMonthDate->format('Y'),
            previousMonth: (int) $previousMonthDate->format('n'),
            nextYear: (int) $nextMonthDate->format('Y'),
            nextMonth: (int) $nextMonthDate->format('n'),
            overtimeCalculationSource: $effectiveSource,
            usesTrackedTime: $useTrackedTime,
            canEditEmployeeRemarks: $canEditEmployeeRemarks,
            availableYears: $availableYears,
            overtimeCredits: $monthCreditViews,
            totalOvertimeCreditMinutes: $totalOvertimeCredit->toInt(),
            totalOvertimeCreditFormatted: $totalOvertimeCredit->formatSigned(),
            totalOvertimeCreditDecimal: $totalOvertimeCredit->toDecimalHours(2),
            totalDeltaMinutes: $totalDelta->toInt(),
            totalDeltaFormatted: $totalDelta->formatSigned(),
            latestRunningOvertimeFormatted: $latestVisibleRunning->formatSigned(),
            latestRunningOvertimeDecimal: $latestVisibleRunning->toDecimalHours(2),
            printDensity: $printDensity,
            openPastPunchCount: $openPastPunchCount,
            isOwnTimesheet: $isOwnTimesheet,
            hasUnpublishedDraftsInMonth: $hasUnpublishedDraftsInMonth,
            tailBoundaryDeltaMinutes: $tailBoundaryDeltaMinutes,
            tailBoundaryDeltaFormatted: $tailBoundaryDeltaMinutes !== 0 ? Minutes::fromInt($tailBoundaryDeltaMinutes)->formatSigned() : null,
            tailBoundaryIsoWeekLabel: $tailBoundaryIsoWeekLabel,
        );

        $activeSignature = $hasActiveSignatureOverride
            ? $activeSignatureOverride
            : $this->signatureRepository?->findActiveForMonth($facility->id, $employee->staff->id, $year, $month);

        $carrier = $hasCarrierOverride
            ? $carrierOverride
            : ($facility->carrierId !== null ? $this->carrierDirectory?->findById($facility->carrierId) : null);

        $signatureSummary = $this->buildSignatureSummary(
            view: $baseView,
            facility: $facility,
            carrier: $carrier,
            staffId: $employee->staff->id,
            actor: $actor,
            activeSignature: $activeSignature,
            includeSignatureImageDataUri: $includeSignatureImageDataUri,
        );

        return $baseView->withSignatureSummary($signatureSummary);
    }

    /**
     * Checks whether any ISO week overlapping the given calendar month contains unpublished draft edits.
     *
     * @param array<int, WorkspaceSnapshot> $snapshotsByYear
     */
    public static function hasUnpublishedDraftsForMonth(array $snapshotsByYear, int $year, int $month): bool
    {
        $firstDay = new \DateTimeImmutable(sprintf('%04d-%02d-01 00:00:00', $year, $month), new \DateTimeZone('UTC'));
        $daysInMonth = (int) $firstDay->format('t');
        /** @var array<string, true> $checkedWeeks */
        $checkedWeeks = [];

        for ($day = 1; $day <= $daysInMonth; ++$day) {
            $date = new \DateTimeImmutable(sprintf('%04d-%02d-%02d 00:00:00', $year, $month, $day), new \DateTimeZone('UTC'));
            $isoWeek = IsoWeek::fromDate($date);
            $weekKey = sprintf('%04d-%02d', $isoWeek->year, $isoWeek->week);
            if (isset($checkedWeeks[$weekKey])) {
                continue;
            }
            $checkedWeeks[$weekKey] = true;

            $yearSnapshot = $snapshotsByYear[$isoWeek->year] ?? null;
            if ($yearSnapshot === null) {
                continue;
            }
            foreach ($yearSnapshot->weeks as $weekRecord) {
                if ($weekRecord->weekNumber === $isoWeek->week && $weekRecord->hasUnpublishedDraftEdits()) {
                    return true;
                }
            }
        }

        return false;
    }

    private function buildSignatureSummary(
        EmployeeTimesheetView $view,
        FacilitySummary $facility,
        ?CarrierSummary $carrier,
        StaffId $staffId,
        AuthenticatedActorInterface $actor,
        ?TimesheetSignatureEntity $activeSignature,
        bool $includeSignatureImageDataUri = false,
    ): TimesheetSignatureSummaryView {
        $visibilityPolicy = $this->signatureVisibilityPolicy ?? new TimesheetSignatureVisibilityPolicy($this->accessPolicy);
        $canViewDetails = $visibilityPolicy->canViewSignature($actor, $facility, $carrier, $staffId);

        // Fail-closed: viewers without EES visibility must not receive status, hash, metadata, or image data URIs.
        if (!$canViewDetails) {
            return new TimesheetSignatureSummaryView(
                status: TimesheetSignatureStatus::Unsigned,
                canSign: false,
                canViewSignatureDetails: false,
                isHiddenByOrgPolicy: false,
            );
        }

        $canSign = $visibilityPolicy->canSign($actor, $facility, $staffId, $view->isCompletedMonth);
        if ($activeSignature === null) {
            return new TimesheetSignatureSummaryView(
                status: TimesheetSignatureStatus::Unsigned,
                canSign: $canSign,
                canViewSignatureDetails: true,
                isHiddenByOrgPolicy: false,
            );
        }

        $currentSnapshot = $this->snapshotHasher->hash($view, $activeSignature->getSnapshotVersion());
        $status = $this->snapshotHasher->evaluateStatus(
            $activeSignature->getSnapshotHashSha256(),
            $currentSnapshot->sha256Hash,
        );

        $signatureImageDataUri = null;
        if (
            $includeSignatureImageDataUri
            && $status !== TimesheetSignatureStatus::Unsigned
            && $activeSignature->getSignatureMode() === TimesheetSignatureMode::DrawnCanvas
            && $activeSignature->hasSignatureImage()
        ) {
            $signatureImageDataUri = $this->signatureStorage?->readDataUri($activeSignature->getSignatureImageFilename());
        }

        return new TimesheetSignatureSummaryView(
            status: $status,
            canSign: $canSign,
            canViewSignatureDetails: true,
            isHiddenByOrgPolicy: false,
            signerNameSnapshot: $activeSignature->getSignerNameSnapshot(),
            signedAtFormatted: $activeSignature->getSignedAtLocal()->format('d.m.Y H:i'),
            signedTimezone: $activeSignature->getSignedTimezone(),
            shortHash: $activeSignature->getShortHash(),
            fullHash: $activeSignature->getSnapshotHashSha256(),
            signatureMode: $activeSignature->getSignatureMode(),
            typedName: $activeSignature->getSignatureTypedName(),
            hasImage: $activeSignature->hasSignatureImage(),
            revision: $activeSignature->getRevision(),
            confirmationText: $activeSignature->getConfirmationText(),
            signatureImageFilename: $activeSignature->getSignatureImageFilename(),
            signedAtUtcFormatted: $activeSignature->getSignedAtUtc()->format('d.m.Y H:i').' UTC',
            snapshotVersion: $activeSignature->getSnapshotVersion(),
            signatureImageDataUri: $signatureImageDataUri,
        );
    }

    private function resolveRowTint(
        ?ProjectedDay $projected,
        bool $isActiveDay,
        AbsenceCodeCatalog $activeCatalog,
    ): string {
        if (!$isActiveDay) {
            return 'inactive';
        }

        if ($projected === null) {
            return 'normal';
        }

        if ($activeCatalog->isSickLeaveNote($projected->rawDayNote)) {
            return 'sick';
        }

        if (
            $activeCatalog->isFacilityFreeDay($projected->facilityDayNotice)
            || $activeCatalog->isLeaveOrHolidayNote($projected->rawDayNote)
        ) {
            return 'leave_or_holiday';
        }

        return 'normal';
    }

    /**
     * @return list<array{start: string, end: string, label: string, isRemote: bool}>
     */
    private function buildWorkBlocks(
        ?ProjectedDay $projected,
        ?OpenPastTimeRecordSummary $openPastPunch,
    ): array {
        if ($openPastPunch !== null) {
            $blocks = [];
            foreach ($openPastPunch->completedBlocks as $idx => $block) {
                $start = $this->formatStart($block) ?? '';
                $end = $this->formatEnd($block) ?? '';
                $blocks[] = [
                    'start' => $start,
                    'end' => $end,
                    'label' => $start.'-'.$end,
                    'isRemote' => ($openPastPunch->completedBlockWorkLocations[$idx] ?? 'on_site') === 'remote',
                ];
            }

            return $blocks;
        }

        if ($projected === null) {
            return [];
        }

        /** @var list<ShiftBlockRecord> $rawBlocks */
        $rawBlocks = [];
        if ($projected->block1 !== null) {
            $rawBlocks[] = $projected->block1;
        }
        if ($projected->block2 !== null) {
            $rawBlocks[] = $projected->block2;
        }
        foreach ($projected->additionalBlocks as $extraBlock) {
            $rawBlocks[] = $extraBlock;
        }

        $blocks = [];
        foreach ($rawBlocks as $idx => $block) {
            $start = $this->formatStart($block) ?? '';
            $end = $this->formatEnd($block) ?? '';
            $isRemote = $projected->trackedTimeUsed
                && (($projected->trackedBlockWorkLocations[$idx] ?? 'on_site') === 'remote');
            $blocks[] = [
                'start' => $start,
                'end' => $end,
                'label' => $start.'-'.$end,
                'isRemote' => $isRemote,
            ];
        }

        return $blocks;
    }

    /**
     * @param list<ShiftBlockRecord> $breakBlocks
     *
     * @return list<string>
     */
    private function formatBreakBlocks(array $breakBlocks): array
    {
        $ranges = [];
        foreach ($breakBlocks as $breakBlock) {
            $ranges[] = sprintf(
                '%02d:%02d-%02d:%02d',
                $breakBlock->startHour,
                $breakBlock->startMinute,
                $breakBlock->endHour,
                $breakBlock->endMinute,
            );
        }

        return $ranges;
    }

    /**
     * Computes deterministic 3-tier A4 print density ('normal' | 'compact' | 'tight')
     * so typical months fill ~88-95% of 1 DIN A4 portrait page while heavy multi-block months
     * still fit cleanly on 1 single page without page-2 spill.
     *
     * @param list<TimesheetDayView>            $dayViews
     * @param list<TimesheetOvertimeCreditView> $monthCreditViews
     */
    private function resolvePrintDensity(array $dayViews, array $monthCreditViews): string
    {
        $extraLines = 0;

        foreach ($dayViews as $day) {
            $blockItems = count($day->workBlocks) + ($day->hasOpenPastPunch ? 1 : 0);
            if ($blockItems >= 3) {
                $extraLines += (int) ceil($blockItems / 2) - 1;
            } elseif ($blockItems === 2) {
                ++$extraLines;
            }

            if (count($day->breakTimeRanges) >= 2) {
                ++$extraLines;
            }

            $remarkLines = 0;
            if ($day->remark !== '') {
                ++$remarkLines;
                if (mb_strlen($day->remark) > 26) {
                    ++$remarkLines;
                }
            }
            if ($day->hasOpenPastPunch) {
                ++$remarkLines;
            }
            if ($day->continuesNextDay) {
                ++$remarkLines;
            }
            if ($day->continuesFromPreviousDay) {
                ++$remarkLines;
            }
            if ($day->manualCorrectionFormatted !== null) {
                ++$remarkLines;
            }
            $remarkLines += count($day->dayCredits);
            if ($day->employeeNote !== null && $day->employeeNote !== '') {
                ++$remarkLines;
            }
            if ($day->actualCorrectionUsed) {
                ++$remarkLines;
            }
            if ($day->hasRemoteWork) {
                $remarkLines += 2;
            }
            if ($day->trackedTimeUsed && $day->spontaneousOvertimeReason !== null) {
                ++$remarkLines;
            }
            if (
                in_array(
                    $day->trackedConfirmationStatus,
                    ['pending_employee_confirmation', 'disputed_by_employee'],
                    true,
                )
                || ($day->wasRetroactivelyEdited && $day->trackedConfirmationStatus !== 'confirmed_by_employee')
            ) {
                ++$remarkLines;
            }

            if ($remarkLines > 1) {
                $extraLines += $remarkLines - 1;
            }
        }

        if ($monthCreditViews !== []) {
            $extraLines += 4 + count($monthCreditViews);
        }

        if ($extraLines <= 6) {
            return 'normal';
        }

        if ($extraLines <= 16) {
            return 'compact';
        }

        return 'tight';
    }

    private function formatStart(?ShiftBlockRecord $block): ?string
    {
        if ($block === null) {
            return null;
        }

        return sprintf('%02d:%02d', $block->startHour, $block->startMinute);
    }

    private function formatEnd(?ShiftBlockRecord $block): ?string
    {
        if ($block === null) {
            return null;
        }

        return sprintf('%02d:%02d', $block->endHour, $block->endMinute);
    }
}
