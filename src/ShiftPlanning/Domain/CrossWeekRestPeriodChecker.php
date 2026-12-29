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
     * then Saturday=6, then Friday=5) as exact minutes since midnight (0..1440, supporting 24:00).
     *
     * @return array{0: ?int, 1: ?int}
     */
    public function extractPreviousWeekLastShiftEndMinutes(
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
            foreach ($blocks as $block) {
                $start = new TimeOfDay($block->startHour, $block->startMinute);
                $range = ($block->endHour === 24 && $block->endMinute === 0)
                    ? TimeRange::untilMidnight($start)
                    : new TimeRange(
                        start: $start,
                        end: new TimeOfDay($block->endHour, $block->endMinute),
                    );
                if (!$range->isValid()) {
                    continue;
                }
                $endMinutes = $range->endMinutes();
                if ($endMinutes > $latestMinutes) {
                    $latestMinutes = $endMinutes;
                }
            }

            if ($latestMinutes >= 0) {
                return [$latestMinutes, $day];
            }
        }

        return [null, null];
    }

    /**
     * Extracts the latest valid shift end time from the previous week (preferring Sunday=7,
     * then Saturday=6, then Friday=5) so Monday rest-period validation detects cross-week conflicts.
     * Note: 24:00 is represented as 23:59 in TimeOfDay; prefer extractPreviousWeekLastShiftEndMinutes() for exact 1440m.
     *
     * @return array{0: ?TimeOfDay, 1: ?int}
     */
    public function extractPreviousWeekLastShiftEnd(
        ?EmployeeWeekRecord $previousWeekRow,
        bool $applyScheduleActualCorrections,
    ): array {
        [$latestMinutes, $day] = $this->extractPreviousWeekLastShiftEndMinutes(
            $previousWeekRow,
            $applyScheduleActualCorrections,
        );

        if ($latestMinutes === null || $day === null) {
            return [null, null];
        }

        if ($latestMinutes >= self::MINUTES_PER_DAY) {
            return [new TimeOfDay(23, 59), $day];
        }

        return [TimeOfDay::fromMinutesSinceMidnight($latestMinutes), $day];
    }

    /**
     * Evaluates the rest interval between the last worked day of the previous week and
     * Monday's earliest shift start in the current week. When $weekStartDate (Monday) is provided,
     * elapsed rest is computed DST-aware in Europe/Berlin timezone.
     */
    public function evaluate(
        ?TimeOfDay $previousWeekLastDayEnd,
        ?int $previousWeekLastDayOfWeek,
        ?int $mondayEarliestStartMinutes,
        bool $isYouth,
        ?int $previousWeekLastDayEndMinutes = null,
        ?\DateTimeImmutable $weekStartDate = null,
    ): ?ShiftValidationError {
        $prevEndMinutes = $previousWeekLastDayEndMinutes ?? $previousWeekLastDayEnd?->toMinutesSinceMidnight();

        if (
            $prevEndMinutes === null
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

        $restMinutes = null;
        if ($weekStartDate !== null) {
            $tz = new \DateTimeZone('Europe/Berlin');
            $mondayLocal = \DateTimeImmutable::createFromFormat('!Y-m-d', $weekStartDate->format('Y-m-d'), $tz);
            if ($mondayLocal !== false) {
                $daysBack = 8 - $previousWeekLastDayOfWeek;
                $prevDayLocal = $mondayLocal->modify(sprintf('-%d days', $daysBack));
                $prevEndAt = $prevEndMinutes >= self::MINUTES_PER_DAY
                    ? $prevDayLocal->modify('+1 day')->setTime(0, 0)
                    : $prevDayLocal->setTime(intdiv($prevEndMinutes, 60), $prevEndMinutes % 60);
                $mondayStartAt = $mondayLocal->setTime(intdiv($mondayEarliestStartMinutes, 60), $mondayEarliestStartMinutes % 60);
                $restMinutes = intdiv($mondayStartAt->getTimestamp() - $prevEndAt->getTimestamp(), 60);
            }
        }

        if ($restMinutes === null) {
            $intermediateDays = 7 - $previousWeekLastDayOfWeek;
            $restMinutes = (self::MINUTES_PER_DAY - $prevEndMinutes)
                + ($intermediateDays * self::MINUTES_PER_DAY)
                + $mondayEarliestStartMinutes;
        }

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
