<?php

declare(strict_types=1);

namespace App\SharedKernel\Domain;

/**
 * Concrete annual summary / rollover period derived from an AnnualCutoffDate.
 *
 * Examples:
 * - Calendar year (31.12.): 2026-01-01 .. 2026-12-31, periodKey "2026", label "2026 (01.01.2026 - 31.12.2026)"
 * - Kita-Jahr (31.07.):     2025-08-01 .. 2026-07-31, periodKey "2025/2026", label "2025/2026 (01.08.2025 - 31.07.2026)"
 */
final readonly class AnnualSummaryPeriod
{
    public function __construct(
        public \DateTimeImmutable $startDate,
        public \DateTimeImmutable $endDate,
        public int $endYear,
        public string $periodKey,
        public string $displayLabel,
        public AnnualCutoffDate $cutoffDate,
    ) {
        if ($endDate < $startDate) {
            throw new \InvalidArgumentException('Enddatum einer Jahresperiode darf nicht vor dem Startdatum liegen.');
        }
    }

    public function startIso(): string
    {
        return $this->startDate->format('Y-m-d');
    }

    public function endIso(): string
    {
        return $this->endDate->format('Y-m-d');
    }

    public function startYear(): int
    {
        return (int) $this->startDate->format('Y');
    }

    public function isCalendarYear(): bool
    {
        return $this->cutoffDate->isCalendarYear();
    }

    public function contains(\DateTimeInterface $date): bool
    {
        $iso = $date->format('Y-m-d');

        return $iso >= $this->startIso() && $iso <= $this->endIso();
    }

    /**
     * Returns all calendar years touched by this period in ascending order
     * (e.g. [2026] for calendar year 2026, or [2025, 2026] for Kita-Jahr 2025/2026).
     *
     * @return list<int>
     */
    public function involvedCalendarYears(): array
    {
        $startYear = $this->startYear();
        if ($startYear === $this->endYear) {
            return [$this->endYear];
        }

        return range($startYear, $this->endYear);
    }

    /**
     * Returns all ISO weeks belonging to this period in chronological order.
     *
     * Partitioning rule: an ISO week belongs to the period containing its Thursday
     * (exact ISO 8601 week-year convention). This guarantees:
     * - For 31.12. (calendar year): exactly KW 01 .. IsoWeek::weeksInYear($endYear).
     * - For any mid-year cut-off (e.g. 31.07.): zero gaps and zero overlaps across consecutive periods.
     *
     * @return list<IsoWeek>
     */
    public function isoWeeks(): array
    {
        if ($this->isCalendarYear()) {
            $weeks = [];
            $totalWeeks = IsoWeek::weeksInYear($this->endYear);
            for ($w = 1; $w <= $totalWeeks; ++$w) {
                $weeks[] = new IsoWeek($this->endYear, $w);
            }

            return $weeks;
        }

        $startIso = $this->startIso();
        $endIso = $this->endIso();

        $cursor = IsoWeek::fromDate($this->startDate);
        if ($cursor->thursday()->format('Y-m-d') < $startIso) {
            $cursor = $cursor->next();
        }

        $weeks = [];
        while ($cursor->thursday()->format('Y-m-d') <= $endIso) {
            $weeks[] = $cursor;
            $cursor = $cursor->next();
        }

        return $weeks;
    }

    public function previous(): self
    {
        return $this->cutoffDate->resolvePeriodByEndYear($this->endYear - 1);
    }

    public function next(): self
    {
        return $this->cutoffDate->resolvePeriodByEndYear($this->endYear + 1);
    }
}
