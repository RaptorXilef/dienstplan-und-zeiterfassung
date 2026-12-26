<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Domain;

use App\Contracts\Workspace\EmployeeWeekRecord;
use App\SharedKernel\Domain\Minutes;
use App\SharedKernel\Domain\TimeOfDay;
use App\SharedKernel\Domain\TimeRange;

/**
 * Pure domain checker for statutory cross-week rest periods between the last worked
 * shift of the previous ISO week (including ISO week 52/53 -> ISO week 1 across years)
 * and the first shift of the current ISO week (ArbZG >= 11h, JArbSchG >= 12h).
 */
final readonly class CrossWeekRestPeriodChecker
{
    public const int MINUTES_PER_DAY = 1440;
    public const int ADULT_MIN_REST_MINUTES = 660; // 11h per ArbZG
    public const int YOUTH_MIN_REST_MINUTES = 720; // 12h per JArbSchG

    /** @var array<int, string> */
    private const array DAY_SHORT_LABELS = [
        1 => 'Mo',
        2 => 'Di',
        3 => 'Mi',
        4 => 'Do',
        5 => 'Fr',
        6 => 'Sa',
        7 => 'So',
    ];

    /**
     * Extracts the latest valid shift end time from the previous week (preferring Sunday=7,
     * then Saturday=6, then Friday=5) so Monday rest-period validation detects cross-week conflicts.
     *
     * @return array{0: ?TimeOfDay, 1: ?int}
     */
    public function extractPreviousWeekLastShiftEnd(
        ?EmployeeWeekRecord $previousWeekRow,
        bool $applyScheduleActualCorrections,
    ): array {
        if ($previousWeekRow === null) {
            return [null, null];
        }

        for ($day = 7; $day >= 5; --$day) {
            $entry = $previousWeekRow->days[$day] ?? null;
            if ($entry === null) {
                continue;
            }

            $blocks = ($applyScheduleActualCorrections && $entry->actualBlock1 !== null)
                ? $entry->allActualBlocks()
                : $entry->allPlannedBlocks();

            $latestMinutes = -1;
            $latestEnd = null;
            foreach ($blocks as $block) {
                $range = new TimeRange(
                    start: new TimeOfDay($block->startHour, $block->startMinute),
                    end: new TimeOfDay($block->endHour, $block->endMinute),
                );
                if (!$range->isValid()) {
                    continue;
                }
                $endMinutes = $range->end->toMinutesSinceMidnight();
                if ($endMinutes > $latestMinutes) {
                    $latestMinutes = $endMinutes;
                    $latestEnd = $range->end;
                }
            }

            if ($latestEnd !== null) {
                return [$latestEnd, $day];
            }
        }

        return [null, null];
    }

    /**
     * Evaluates the rest interval between the last worked day of the previous week and
     * Monday's earliest shift start in the current week.
     */
    public function evaluate(
        ?TimeOfDay $previousWeekLastDayEnd,
        ?int $previousWeekLastDayOfWeek,
        ?int $mondayEarliestStartMinutes,
        bool $isYouth,
    ): ?ShiftValidationError {
        if (
            $previousWeekLastDayEnd === null
            || $previousWeekLastDayOfWeek === null
            || $previousWeekLastDayOfWeek < 1
            || $previousWeekLastDayOfWeek > 7
            || $mondayEarliestStartMinutes === null
        ) {
            return null;
        }

        $minRestMinutes = $isYouth ? self::YOUTH_MIN_REST_MINUTES : self::ADULT_MIN_REST_MINUTES;
        $minRestHours = intdiv($minRestMinutes, 60);
        $lawLabel = $isYouth ? 'JArbSchG' : 'ArbZG';

        $prevEndMinutes = $previousWeekLastDayEnd->toMinutesSinceMidnight();
        $intermediateDays = 7 - $previousWeekLastDayOfWeek;
        $restMinutes = (self::MINUTES_PER_DAY - $prevEndMinutes)
            + ($intermediateDays * self::MINUTES_PER_DAY)
            + $mondayEarliestStartMinutes;

        if ($restMinutes >= $minRestMinutes) {
            return null;
        }

        $prevLabel = self::DAY_SHORT_LABELS[$previousWeekLastDayOfWeek];

        return new ShiftValidationError(
            code: ShiftValidationErrorCode::RestPeriodViolation,
            message: sprintf(
                'Vorwoche %s -> Mo: Ruhezeit unterschritten (%s h statt mind. %d Std. nach %s).',
                $prevLabel,
                Minutes::fromInt(max(0, $restMinutes))->format(),
                $minRestHours,
                $lawLabel,
            ),
            dayOfWeek: 1,
            blockNumber: 1,
        );
    }
}
