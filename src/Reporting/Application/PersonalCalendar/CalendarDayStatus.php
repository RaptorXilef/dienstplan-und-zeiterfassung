<?php

declare(strict_types=1);

namespace App\Reporting\Application\PersonalCalendar;

enum CalendarDayStatus: string
{
    case Sick = 'sick';
    case Vacation = 'vacation';
    case OvertimeReduction = 'overtime_reduction';
    case WorkedRemote = 'worked_remote';
    case WorkedOnSite = 'worked_onsite';
    case FlextimePlanned = 'flextime_planned';
    case ShiftPlanned = 'shift_planned';
    case PlannedFree = 'planned_free';
    case Holiday = 'holiday';
    case Weekend = 'weekend';
    case NonWorking = 'non_working';
    case Inactive = 'inactive';

    public function cssClass(): string
    {
        return match ($this) {
            self::Sick => 'cal-status-sick',
            self::Vacation => 'cal-status-vacation',
            self::OvertimeReduction => 'cal-status-overtime',
            self::WorkedRemote => 'cal-status-worked-remote',
            self::WorkedOnSite => 'cal-status-worked-onsite',
            self::FlextimePlanned => 'cal-status-flextime',
            self::ShiftPlanned => 'cal-status-shift-planned',
            self::PlannedFree => 'cal-status-planned-free',
            self::Holiday => 'cal-status-holiday',
            self::Weekend => 'cal-status-weekend',
            self::NonWorking => 'cal-status-non-working',
            self::Inactive => 'cal-status-inactive',
        };
    }

    public function defaultLabel(): string
    {
        return match ($this) {
            self::Sick => 'Krank',
            self::Vacation => 'Urlaub',
            self::OvertimeReduction => 'Gleittag',
            self::WorkedRemote => 'Homeoffice',
            self::WorkedOnSite => 'Gearbeitet',
            self::FlextimePlanned => 'Gleitzeit',
            self::ShiftPlanned => 'Geplant',
            self::PlannedFree => 'Frei',
            self::Holiday => 'Feiertag',
            self::Weekend => 'Wochenende',
            self::NonWorking => 'Kein Dienst',
            self::Inactive => 'Inaktiv',
        };
    }

    public function showsCompactPill(): bool
    {
        return match ($this) {
            self::Sick,
            self::Vacation,
            self::OvertimeReduction,
            self::FlextimePlanned,
            self::PlannedFree,
            self::Holiday,
            self::Inactive => true,
            self::WorkedRemote,
            self::WorkedOnSite,
            self::ShiftPlanned,
            self::Weekend,
            self::NonWorking => false,
        };
    }

    public function isAbsence(): bool
    {
        return match ($this) {
            self::Sick,
            self::Vacation,
            self::OvertimeReduction => true,
            default => false,
        };
    }

    public function isWorked(): bool
    {
        return $this === self::WorkedOnSite || $this === self::WorkedRemote;
    }
}
