<?php

declare(strict_types=1);

namespace App\Reporting\Application\PersonalCalendar;

use App\SharedKernel\Domain\IsoWeek;
use App\SharedKernel\Domain\Minutes;

final readonly class BuildPersonalCalendarMonthHandler
{
    public function __construct(
        private PersonalCalendarProjectionLoader $loader,
    ) {
    }

    public function handle(BuildPersonalCalendarMonthQuery $query): PersonalCalendarMonthView
    {
        if ($query->month < 1 || $query->month > 12) {
            throw new \InvalidArgumentException(sprintf('Monat muss zwischen 1 und 12 liegen, erhalten: %d.', $query->month));
        }

        $context = $this->loader->load(
            facilityId: $query->facilityId,
            year: $query->year,
            staffId: $query->staffId,
            actor: $query->actor,
        );

        $today = $context->today;
        $tz = $today->getTimezone();
        $firstDay = new \DateTimeImmutable(sprintf('%04d-%02d-01 00:00:00', $query->year, $query->month), $tz);
        $prevMonthDate = $firstDay->modify('-1 month');
        $nextMonthDate = $firstDay->modify('+1 month');

        $jumpRefDate = ((int) $today->format('Y') === $query->year && (int) $today->format('n') === $query->month)
            ? $today
            : $firstDay;
        $jumpIsoWeek = IsoWeek::fromDate($jumpRefDate);

        $monthName = PersonalCalendarProjectionLoader::MONTH_NAMES[$query->month];

        if (!$context->workspaceLoaded || $context->employeeProjection === null) {
            return new PersonalCalendarMonthView(
                facilityId: $context->facility->id->toString(),
                facilityName: $context->facility->name,
                workspaceLoaded: false,
                staffId: $context->staffId,
                staffDisplayName: $context->staffDisplayName,
                areaName: null,
                flextimeModeLabel: null,
                year: $query->year,
                month: $query->month,
                monthName: $monthName,
                availableYears: $context->availableYears,
                previousYear: (int) $prevMonthDate->format('Y'),
                previousMonth: (int) $prevMonthDate->format('n'),
                nextYear: (int) $nextMonthDate->format('Y'),
                nextMonth: (int) $nextMonthDate->format('n'),
                todayIso: $today->format('Y-m-d'),
                todayYear: (int) $today->format('Y'),
                todayMonth: (int) $today->format('n'),
                jumpWeekIsoYear: $jumpIsoWeek->year,
                jumpWeekNumber: $jumpIsoWeek->week,
                isOwnCalendar: $context->isOwnCalendar,
                canSwitchStaff: false,
                selectableStaff: [],
                canViewTimesheet: $context->canViewTimesheet,
                canAccessAbsenceRequests: $context->canAccessAbsenceRequests,
                timeTrackingEnabled: $context->timeTrackingEnabled,
                publishedOnly: $context->publishedOnly,
                totalTargetFormatted: '00:00',
                totalNetFormatted: '00:00',
                deltaFormatted: '+00:00',
                deltaMinutes: 0,
                workedDays: 0,
                remoteWorkDays: 0,
                absenceDays: 0,
                eventDays: 0,
                weeks: [],
                days: [],
            );
        }

        $daysInMonth = (int) $firstDay->format('t');
        $totalTargetMinutes = 0;
        $totalNetMinutes = 0;
        $totalDeltaMinutes = 0;
        $workedDays = 0;
        $remoteWorkDays = 0;
        $absenceDays = 0;
        $eventDays = 0;

        /** @var list<CalendarDayCellView> $allDays */
        $allDays = [];
        /** @var list<CalendarWeekRowView> $weeks */
        $weeks = [];

        $leadingEmpty = ((int) $firstDay->format('N')) - 1;
        /** @var list<?CalendarDayCellView> $currentRow */
        $currentRow = array_fill(0, $leadingEmpty, null);
        $currentRowIsoWeek = IsoWeek::fromDate($firstDay);

        for ($dayNum = 1; $dayNum <= $daysInMonth; ++$dayNum) {
            $date = new \DateTimeImmutable(sprintf('%04d-%02d-%02d 00:00:00', $query->year, $query->month, $dayNum), $tz);
            $cell = $this->loader->buildDayCell($context, $date, includeTimeline: true);
            $allDays[] = $cell;

            $projected = $context->employeeProjection->daysByIsoDate[$cell->isoDate] ?? null;
            if ($projected !== null) {
                $totalTargetMinutes += $projected->effectiveDailyTarget->toInt();
                $totalNetMinutes += $projected->netTime->toInt();
                $totalDeltaMinutes += $projected->dailyDelta->toInt();
            }

            if ($cell->status->isWorked()) {
                ++$workedDays;
            }
            if ($cell->hasRemoteWork) {
                ++$remoteWorkDays;
            }
            if ($cell->status->isAbsence()) {
                ++$absenceDays;
            }
            if ($cell->hasEvents) {
                ++$eventDays;
            }

            if ($currentRow === []) {
                $currentRowIsoWeek = IsoWeek::fromDate($date);
            }
            $currentRow[] = $cell;

            if (count($currentRow) === 7) {
                $weeks[] = new CalendarWeekRowView(
                    isoYear: $currentRowIsoWeek->year,
                    isoWeek: $currentRowIsoWeek->week,
                    days: $currentRow,
                );
                $currentRow = [];
            }
        }

        if ($currentRow !== []) {
            while (count($currentRow) < 7) {
                $currentRow[] = null;
            }
            $weeks[] = new CalendarWeekRowView(
                isoYear: $currentRowIsoWeek->year,
                isoWeek: $currentRowIsoWeek->week,
                days: $currentRow,
            );
        }

        return new PersonalCalendarMonthView(
            facilityId: $context->facility->id->toString(),
            facilityName: $context->facility->name,
            workspaceLoaded: true,
            staffId: $context->staffId,
            staffDisplayName: $context->staffDisplayName,
            areaName: $context->areaName,
            flextimeModeLabel: $context->flextimeModeLabel,
            year: $query->year,
            month: $query->month,
            monthName: $monthName,
            availableYears: $context->availableYears,
            previousYear: (int) $prevMonthDate->format('Y'),
            previousMonth: (int) $prevMonthDate->format('n'),
            nextYear: (int) $nextMonthDate->format('Y'),
            nextMonth: (int) $nextMonthDate->format('n'),
            todayIso: $today->format('Y-m-d'),
            todayYear: (int) $today->format('Y'),
            todayMonth: (int) $today->format('n'),
            jumpWeekIsoYear: $jumpIsoWeek->year,
            jumpWeekNumber: $jumpIsoWeek->week,
            isOwnCalendar: $context->isOwnCalendar,
            canSwitchStaff: $context->canSwitchStaff,
            selectableStaff: $context->selectableStaff,
            canViewTimesheet: $context->canViewTimesheet,
            canAccessAbsenceRequests: $context->canAccessAbsenceRequests,
            timeTrackingEnabled: $context->timeTrackingEnabled,
            publishedOnly: $context->publishedOnly,
            totalTargetFormatted: Minutes::fromInt($totalTargetMinutes)->format(),
            totalNetFormatted: Minutes::fromInt($totalNetMinutes)->format(),
            deltaFormatted: Minutes::fromInt($totalDeltaMinutes)->formatSigned(),
            deltaMinutes: $totalDeltaMinutes,
            workedDays: $workedDays,
            remoteWorkDays: $remoteWorkDays,
            absenceDays: $absenceDays,
            eventDays: $eventDays,
            weeks: $weeks,
            days: $allDays,
        );
    }
}
