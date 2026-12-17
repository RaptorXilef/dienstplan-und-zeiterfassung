<?php

declare(strict_types=1);

namespace App\SharedKernel\Domain;

/**
 * Immutable value object representing the recurring annual summary / rollover cut-off date
 * (Jahresabschluss-Stichtag), e.g. 31.12. (calendar year) or 31.07. (Kita-Jahr 01.08. - 31.07.).
 *
 * Leap-year handling:
 * - Standard calendar days (e.g. 31.12., 31.07., 31.08., 31.03., 28.02.) resolve to the exact day in every year.
 * - Impossible month/day pairs (e.g. Feb 30, Feb 31, Apr 31) are rejected immediately.
 * - If Feb 29 (29.02.) is configured, it resolves to Feb 29 in leap years and is cleanly clamped
 *   to Feb 28 in non-leap years so consecutive annual periods remain gap-free and overlap-free.
 */
final readonly class AnnualCutoffDate implements \Stringable
{
    public const int DEFAULT_MONTH = 12;
    public const int DEFAULT_DAY = 31;

    public const int KITA_YEAR_MONTH = 7;
    public const int KITA_YEAR_DAY = 31;

    public const int MIN_YEAR = 2000;
    public const int MAX_YEAR = 2100;

    public function __construct(
        public int $month = self::DEFAULT_MONTH,
        public int $day = self::DEFAULT_DAY,
    ) {
        if ($month < 1 || $month > 12) {
            throw new \InvalidArgumentException(sprintf('Der Monat fuer den Jahresabschluss-Stichtag muss zwischen 1 und 12 liegen, erhalten: %d.', $month));
        }

        $maxDay = self::maxDayForMonth($month);
        if ($day < 1 || $day > $maxDay) {
            throw new \InvalidArgumentException(sprintf('Der Tag %d ist fuer Monat %d nicht gueltig (erlaubt: 1 bis %d).', $day, $month, $maxDay));
        }
    }

    public static function calendarYear(): self
    {
        return new self(self::DEFAULT_MONTH, self::DEFAULT_DAY);
    }

    public static function kitaYear(): self
    {
        return new self(self::KITA_YEAR_MONTH, self::KITA_YEAR_DAY);
    }

    public static function fromMonthDay(int $month, int $day): self
    {
        return new self($month, $day);
    }

    public static function fromNullableMonthDay(?int $month, ?int $day): ?self
    {
        if ($month === null && $day === null) {
            return null;
        }

        if ($month === null || $day === null) {
            throw new \InvalidArgumentException('Fuer einen eigenen Jahresabschluss-Stichtag muessen sowohl Tag als auch Monat angegeben werden.');
        }

        return new self($month, $day);
    }

    public static function maxDayForMonth(int $month): int
    {
        return match ($month) {
            1, 3, 5, 7, 8, 10, 12 => 31,
            4, 6, 9, 11 => 30,
            2 => 29,
            default => throw new \InvalidArgumentException(sprintf('Ungueltiger Monat %d.', $month)),
        };
    }

    public function formatGerman(): string
    {
        return sprintf('%02d.%02d.', $this->day, $this->month);
    }

    public function formatShortDescription(): string
    {
        if ($this->isCalendarYear()) {
            return '31.12. (Kalenderjahr)';
        }

        if ($this->month === self::KITA_YEAR_MONTH && $this->day === self::KITA_YEAR_DAY) {
            return '31.07. (Kita-Jahr)';
        }

        return $this->formatGerman();
    }

    public function isCalendarYear(): bool
    {
        return $this->month === self::DEFAULT_MONTH && $this->day === self::DEFAULT_DAY;
    }

    public function equals(self $other): bool
    {
        return $this->month === $other->month && $this->day === $other->day;
    }

    /**
     * Resolves the concrete calendar cut-off date in the given year (UTC midnight),
     * clamping Feb 29 to Feb 28 in non-leap years.
     */
    public function resolveCutoffDateInYear(int $year): \DateTimeImmutable
    {
        if ($year < 1 || $year > 9999) {
            throw new \InvalidArgumentException(sprintf('Jahr muss zwischen 1 und 9999 liegen, erhalten: %d.', $year));
        }

        $utc = new \DateTimeZone('UTC');
        $firstOfMonth = new \DateTimeImmutable(sprintf('%04d-%02d-01 00:00:00', $year, $this->month), $utc);
        $daysInMonth = (int) $firstOfMonth->format('t');
        $effectiveDay = min($this->day, $daysInMonth);

        return new \DateTimeImmutable(sprintf('%04d-%02d-%02d 00:00:00', $year, $this->month, $effectiveDay), $utc);
    }

    /**
     * Resolves the annual summary period that ends on this cut-off date in the given $endYear.
     *
     * Examples:
     * - 31.12. with endYear 2026 => 2026-01-01 .. 2026-12-31 ("2026")
     * - 31.07. with endYear 2026 => 2025-08-01 .. 2026-07-31 ("2025/2026")
     * - 31.07. with endYear 2027 => 2026-08-01 .. 2027-07-31 ("2026/2027")
     */
    public function resolvePeriodByEndYear(int $endYear): AnnualSummaryPeriod
    {
        if ($endYear < self::MIN_YEAR || $endYear > self::MAX_YEAR) {
            throw new \InvalidArgumentException(sprintf('Abschlussjahr muss zwischen %d und %d liegen, erhalten: %d.', self::MIN_YEAR, self::MAX_YEAR, $endYear));
        }

        $utc = new \DateTimeZone('UTC');
        $endDate = $this->resolveCutoffDateInYear($endYear);

        if ($this->isCalendarYear()) {
            $startDate = new \DateTimeImmutable(sprintf('%04d-01-01 00:00:00', $endYear), $utc);
        } else {
            $previousCutoff = $this->resolveCutoffDateInYear($endYear - 1);
            $startDate = $previousCutoff->modify('+1 day');
        }

        $startYear = (int) $startDate->format('Y');
        $periodKey = $startYear === $endYear
            ? sprintf('%04d', $endYear)
            : sprintf('%04d/%04d', $startYear, $endYear);

        $displayLabel = sprintf(
            '%s (%s - %s)',
            $periodKey,
            $startDate->format('d.m.Y'),
            $endDate->format('d.m.Y'),
        );

        return new AnnualSummaryPeriod(
            startDate: $startDate,
            endDate: $endDate,
            endYear: $endYear,
            periodKey: $periodKey,
            displayLabel: $displayLabel,
            cutoffDate: $this,
        );
    }

    /**
     * Resolves the annual summary period that contains the given calendar date.
     *
     * Examples for 31.07.:
     * - 2026-07-31 => 2025/2026 (2025-08-01 .. 2026-07-31)
     * - 2026-08-01 => 2026/2027 (2026-08-01 .. 2027-07-31)
     */
    public function resolvePeriodForDate(\DateTimeInterface $date): AnnualSummaryPeriod
    {
        $calendarYear = (int) $date->format('Y');
        $dateIso = $date->format('Y-m-d');
        $cutoffThisYearIso = $this->resolveCutoffDateInYear($calendarYear)->format('Y-m-d');

        $endYear = $dateIso <= $cutoffThisYearIso ? $calendarYear : $calendarYear + 1;

        return $this->resolvePeriodByEndYear($endYear);
    }

    public function __toString(): string
    {
        return $this->formatGerman();
    }
}
