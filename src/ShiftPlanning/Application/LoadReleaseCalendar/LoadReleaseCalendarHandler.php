<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Application\LoadReleaseCalendar;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\IsoWeek;
use App\ShiftPlanning\Application\MultiYearScheduleWorkspaceResolver;
use App\ShiftPlanning\Application\ScheduleAccessDeniedException;
use App\ShiftPlanning\Application\ScheduleFacilityNotFoundException;
use App\ShiftPlanning\Application\ScheduleViewPolicy;
use App\ShiftPlanning\Domain\WeekDraftDiffEvaluator;
use App\ShiftPlanning\Domain\WeekPublicationStatus;

final readonly class LoadReleaseCalendarHandler
{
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

    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private MultiYearScheduleWorkspaceResolver $multiYearResolver,
        private ClockInterface $clock,
        private ScheduleViewPolicy $policy = new ScheduleViewPolicy(),
        private WeekDraftDiffEvaluator $diffEvaluator = new WeekDraftDiffEvaluator(),
    ) {
    }

    public function handle(LoadReleaseCalendarQuery $query): ReleaseCalendarView
    {
        if (!$this->policy->canEditAny($query->actor)) {
            throw new ScheduleAccessDeniedException('Keine Berechtigung fuer die Freigabe-Uebersicht.');
        }

        $facility = $this->facilityDirectory->findSummaryById($query->facilityId);
        if ($facility === null) {
            throw ScheduleFacilityNotFoundException::forId($query->facilityId);
        }

        $areas = $this->facilityDirectory->findAreasByFacilityId($query->facilityId);
        $now = $this->clock->now();
        $todayWeek = IsoWeek::fromDate($now);
        $currentCalendarYear = (int) $now->format('Y');
        $weeksInYear = IsoWeek::weeksInYear($query->year);

        $resolved = $this->multiYearResolver->resolveForWeek(
            facility: $facility,
            areas: $areas,
            isoWeek: new IsoWeek($query->year, 1),
            currentCalendarYear: $currentCalendarYear,
        );

        if ($resolved === null) {
            return new ReleaseCalendarView(
                facilityId: $facility->id->toString(),
                facilityName: $facility->name,
                storageMode: $facility->storageMode,
                year: $query->year,
                weeksInYear: $weeksInYear,
                availableYears: $this->multiYearResolver->buildAvailableYears([], $query->year, $currentCalendarYear, $facility->planningYear),
                workspaceLoaded: false,
                isDirty: false,
                schedulePublishEmailScope: $facility->effectiveSchedulePublishEmailScope,
                months: [],
                totalWeeks: $weeksInYear,
                publishedCount: 0,
                draftCount: 0,
                modifiedCount: 0,
                emptyCount: $weeksInYear,
                openCount: 0,
            );
        }

        $snapshot = $resolved['snapshot'];

        /** @var array<int, WeekScheduleRecord> $weeksByNumber */
        $weeksByNumber = [];
        foreach ($snapshot->weeks as $weekRecord) {
            $weeksByNumber[$weekRecord->weekNumber] = $weekRecord;
        }

        /** @var array<int, list<ReleaseCalendarWeekItem>> $itemsByMonth */
        $itemsByMonth = [];
        $publishedCount = 0;
        $draftCount = 0;
        $modifiedCount = 0;
        $emptyCount = 0;

        $berlinTz = new \DateTimeZone('Europe/Berlin');

        for ($weekNumber = 1; $weekNumber <= $weeksInYear; ++$weekNumber) {
            $isoWeek = new IsoWeek($query->year, $weekNumber);
            $weekRecord = $weeksByNumber[$weekNumber] ?? null;
            $diff = $this->diffEvaluator->evaluate($weekRecord);
            $status = $diff->status;

            match ($status) {
                WeekPublicationStatus::Published => ++$publishedCount,
                WeekPublicationStatus::Draft => ++$draftCount,
                WeekPublicationStatus::ModifiedAfterPublish => ++$modifiedCount,
                WeekPublicationStatus::Empty => ++$emptyCount,
            };

            $hasWeekendEntries = $weekRecord !== null && $weekRecord->hasWeekendEntries();
            $rangeEndDay = $hasWeekendEntries ? 7 : 5;
            $dateRangeLabel = sprintf(
                '%s - %s',
                $isoWeek->monday()->format('d.m.'),
                $isoWeek->weekday($rangeEndDay)->format('d.m.'),
            );

            $monthNumber = (int) $isoWeek->thursday()->format('n');
            $monthName = self::MONTH_NAMES[$monthNumber];

            $plannedShiftCount = $weekRecord !== null ? $this->countPlannedShifts($weekRecord) : 0;
            $changedCellCount = $status === WeekPublicationStatus::ModifiedAfterPublish
                ? ($diff->changedCellCount() + count($diff->changedNoticeDays))
                : 0;

            $publishedAtFormatted = $weekRecord?->publishedAt !== null
                ? $weekRecord->publishedAt->setTimezone($berlinTz)->format('d.m.Y H:i')
                : null;

            $itemsByMonth[$monthNumber][] = new ReleaseCalendarWeekItem(
                year: $query->year,
                weekNumber: $weekNumber,
                weekKey: $isoWeek->format(),
                dateRangeLabel: $dateRangeLabel,
                monthNumber: $monthNumber,
                monthName: $monthName,
                status: $status,
                plannedShiftCount: $plannedShiftCount,
                changedCellCount: $changedCellCount,
                hasWeekendEntries: $hasWeekendEntries,
                isReleasable: $status->hasUnpublishedChanges(),
                isCurrentWeek: $isoWeek->equals($todayWeek),
                publishedAtFormatted: $publishedAtFormatted,
            );
        }

        ksort($itemsByMonth);

        /** @var list<ReleaseCalendarMonthGroup> $months */
        $months = [];
        foreach ($itemsByMonth as $monthNumber => $weekItems) {
            $months[] = new ReleaseCalendarMonthGroup(
                monthNumber: $monthNumber,
                monthName: self::MONTH_NAMES[$monthNumber] ?? sprintf('Monat %d', $monthNumber),
                weeks: $weekItems,
            );
        }

        return new ReleaseCalendarView(
            facilityId: $facility->id->toString(),
            facilityName: $facility->name,
            storageMode: $facility->storageMode,
            year: $query->year,
            weeksInYear: $weeksInYear,
            availableYears: $resolved['availableYears'],
            workspaceLoaded: true,
            isDirty: $resolved['isDirty'],
            schedulePublishEmailScope: $facility->effectiveSchedulePublishEmailScope,
            months: $months,
            totalWeeks: $weeksInYear,
            publishedCount: $publishedCount,
            draftCount: $draftCount,
            modifiedCount: $modifiedCount,
            emptyCount: $emptyCount,
            openCount: $draftCount + $modifiedCount,
        );
    }

    private function countPlannedShifts(WeekScheduleRecord $weekRecord): int
    {
        $count = 0;
        foreach ($weekRecord->employeeRows as $row) {
            foreach ($row->days as $entry) {
                if ($this->hasVisibleContent($entry)) {
                    ++$count;
                }
            }
        }

        return $count;
    }

    private function hasVisibleContent(DayEntryRecord $entry): bool
    {
        if ($entry->allPlannedBlocks() !== []) {
            return true;
        }

        if ($entry->dayNote !== null && trim($entry->dayNote) !== '') {
            return true;
        }

        return $entry->dayEvents !== [];
    }
}
