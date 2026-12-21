<?php

declare(strict_types=1);

namespace App\Reporting\Application\PersonalCalendar;

use App\SharedKernel\Domain\IsoWeek;

final readonly class BuildPersonalCalendarYearHandler
{
    public function __construct(
        private PersonalCalendarProjectionLoader $loader,
    ) {
    }

    public function handle(BuildPersonalCalendarYearQuery $query): PersonalCalendarYearView
    {
        $context = $this->loader->load(
            facilityId: $query->facilityId,
            year: $query->year,
            staffId: $query->staffId,
            actor: $query->actor,
        );

        $today = $context->today;
        $todayIsoWeek = IsoWeek::fromDate($today);
        $tz = $today->getTimezone();

        if (!$context->workspaceLoaded || $context->employeeProjection === null) {
            return new PersonalCalendarYearView(
                facilityId: $context->facility->id->toString(),
                facilityName: $context->facility->name,
                workspaceLoaded: false,
                staffId: $context->staffId,
                staffDisplayName: $context->staffDisplayName,
                areaName: null,
                flextimeModeLabel: null,
                year: $query->year,
                availableYears: $context->availableYears,
                previousYear: $query->year - 1,
                nextYear: $query->year + 1,
                todayIso: $today->format('Y-m-d'),
                todayYear: (int) $today->format('Y'),
                todayMonth: (int) $today->format('n'),
                todayIsoYear: $todayIsoWeek->year,
                todayIsoWeek: $todayIsoWeek->week,
                isOwnCalendar: $context->isOwnCalendar,
                canSwitchStaff: false,
                selectableStaff: [],
                canViewTimesheet: $context->canViewTimesheet,
                canAccessAbsenceRequests: $context->canAccessAbsenceRequests,
                timeTrackingEnabled: $context->timeTrackingEnabled,
                publishedOnly: $context->publishedOnly,
                workedDays: 0,
                remoteWorkDays: 0,
                vacationUsedDays: 0.0,
                vacationRemainingDays: 0.0,
                azvRemainingDays: 0.0,
                regenerationRemainingDays: 0.0,
                sickDays: 0,
                overtimeReductionDays: 0,
                eventDays: 0,
                overtimeBalanceFormatted: '+00:00',
                overtimeBalanceMinutes: 0,
                totalTargetFormatted: '00:00',
                totalNetFormatted: '00:00',
                months: [],
            );
        }

        $totalWorkedDays = 0;
        $totalRemoteDays = 0;
        $totalSickDays = 0;
        $totalOvertimeReductionDays = 0;
        $totalEventDays = 0;

        /** @var list<CalendarMonthBlock> $months */
        $months = [];

        for ($month = 1; $month <= 12; ++$month) {
            $firstDay = new \DateTimeImmutable(sprintf('%04d-%02d-01 00:00:00', $query->year, $month), $tz);
            $daysInMonth = (int) $firstDay->format('t');
            $leadingEmptyCells = ((int) $firstDay->format('N')) - 1;

            $monthWorked = 0;
            $monthRemote = 0;
            $monthAbsences = 0;
            $monthEvents = 0;

            /** @var list<CalendarDayCellView> $monthDays */
            $monthDays = [];
            for ($dayNum = 1; $dayNum <= $daysInMonth; ++$dayNum) {
                $date = new \DateTimeImmutable(sprintf('%04d-%02d-%02d 00:00:00', $query->year, $month, $dayNum), $tz);
                $cell = $this->loader->buildDayCell($context, $date, includeTimeline: false);
                $monthDays[] = $cell;

                if ($cell->status->isWorked()) {
                    ++$monthWorked;
                    ++$totalWorkedDays;
                }
                if ($cell->hasRemoteWork) {
                    ++$monthRemote;
                    ++$totalRemoteDays;
                }
                if ($cell->status->isAbsence()) {
                    ++$monthAbsences;
                }
                if ($cell->status === CalendarDayStatus::Sick) {
                    ++$totalSickDays;
                } elseif ($cell->status === CalendarDayStatus::OvertimeReduction) {
                    ++$totalOvertimeReductionDays;
                }
                if ($cell->hasEvents) {
                    ++$monthEvents;
                    ++$totalEventDays;
                }
            }

            $months[] = new CalendarMonthBlock(
                year: $query->year,
                month: $month,
                monthName: PersonalCalendarProjectionLoader::MONTH_NAMES[$month],
                monthShortName: PersonalCalendarProjectionLoader::MONTH_SHORT_NAMES[$month],
                leadingEmptyCells: $leadingEmptyCells,
                days: $monthDays,
                workedDays: $monthWorked,
                remoteDays: $monthRemote,
                absenceDays: $monthAbsences,
                eventDays: $monthEvents,
            );
        }

        $emp = $context->employeeProjection;
        $vacationUsed = round(max(0.0, $emp->startAccounts->vacationDays - $emp->endAccounts->vacationDays), 2);
        $sickCountFromProjection = $emp->annualCounters->krank
            + $emp->annualCounters->kindkrank
            + $emp->annualCounters->krankMitAttest
            + $emp->annualCounters->karenztag;
        $effectiveSickDays = max($totalSickDays, $sickCountFromProjection);

        return new PersonalCalendarYearView(
            facilityId: $context->facility->id->toString(),
            facilityName: $context->facility->name,
            workspaceLoaded: true,
            staffId: $context->staffId,
            staffDisplayName: $context->staffDisplayName,
            areaName: $context->areaName,
            flextimeModeLabel: $context->flextimeModeLabel,
            year: $query->year,
            availableYears: $context->availableYears,
            previousYear: $query->year - 1,
            nextYear: $query->year + 1,
            todayIso: $today->format('Y-m-d'),
            todayYear: (int) $today->format('Y'),
            todayMonth: (int) $today->format('n'),
            todayIsoYear: $todayIsoWeek->year,
            todayIsoWeek: $todayIsoWeek->week,
            isOwnCalendar: $context->isOwnCalendar,
            canSwitchStaff: $context->canSwitchStaff,
            selectableStaff: $context->selectableStaff,
            canViewTimesheet: $context->canViewTimesheet,
            canAccessAbsenceRequests: $context->canAccessAbsenceRequests,
            timeTrackingEnabled: $context->timeTrackingEnabled,
            publishedOnly: $context->publishedOnly,
            workedDays: $totalWorkedDays,
            remoteWorkDays: $totalRemoteDays,
            vacationUsedDays: $vacationUsed,
            vacationRemainingDays: round($emp->endAccounts->vacationDays, 2),
            azvRemainingDays: round($emp->endAccounts->azvDays, 2),
            regenerationRemainingDays: round($emp->endAccounts->regenerationDays, 2),
            sickDays: $effectiveSickDays,
            overtimeReductionDays: $totalOvertimeReductionDays,
            eventDays: $totalEventDays,
            overtimeBalanceFormatted: $emp->endOvertimeBalance->formatSigned(),
            overtimeBalanceMinutes: $emp->endOvertimeBalance->toInt(),
            totalTargetFormatted: $emp->totalTargetTime->format(),
            totalNetFormatted: $emp->totalNetTime->format(),
            months: $months,
        );
    }
}
