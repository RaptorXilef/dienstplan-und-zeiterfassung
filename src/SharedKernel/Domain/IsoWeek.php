<?php

declare(strict_types=1);

namespace App\SharedKernel\Domain;

final readonly class IsoWeek implements \Stringable
{
    public const int MIN_WEEK = 1;
    public const int MAX_WEEK = 53;

    public function __construct(
        public int $year,
        public int $week,
    ) {
        if ($year < 1 || $year > 9999) {
            throw new \InvalidArgumentException(sprintf('ISO week year must be between 1 and 9999, got %d.', $year));
        }

        $maxWeeks = self::weeksInYear($year);

        if ($week < self::MIN_WEEK || $week > $maxWeeks) {
            throw new \InvalidArgumentException(sprintf('ISO week for year %d must be between 1 and %d, got %d.', $year, $maxWeeks, $week));
        }
    }

    public static function weeksInYear(int $year): int
    {
        if ($year < 1 || $year > 9999) {
            throw new \InvalidArgumentException(sprintf('ISO week year must be between 1 and 9999, got %d.', $year));
        }

        $december28 = new \DateTimeImmutable(sprintf('%04d-12-28 00:00:00', $year), new \DateTimeZone('UTC'));

        return (int) $december28->format('W');
    }

    public static function fromDate(\DateTimeInterface $date): self
    {
        return new self(
            (int) $date->format('o'),
            (int) $date->format('W'),
        );
    }

    public function monday(): \DateTimeImmutable
    {
        return $this->weekday(1);
    }

    public function tuesday(): \DateTimeImmutable
    {
        return $this->weekday(2);
    }

    public function wednesday(): \DateTimeImmutable
    {
        return $this->weekday(3);
    }

    public function thursday(): \DateTimeImmutable
    {
        return $this->weekday(4);
    }

    public function friday(): \DateTimeImmutable
    {
        return $this->weekday(5);
    }

    public function saturday(): \DateTimeImmutable
    {
        return $this->weekday(6);
    }

    public function sunday(): \DateTimeImmutable
    {
        return $this->weekday(7);
    }

    public function dayDate(int $dayOfWeek): \DateTimeImmutable
    {
        return $this->weekday($dayOfWeek);
    }

    public function weekday(int $isoDayOfWeek): \DateTimeImmutable
    {
        if ($isoDayOfWeek < 1 || $isoDayOfWeek > 7) {
            throw new \InvalidArgumentException(sprintf('ISO day of week must be between 1 (Monday) and 7 (Sunday), got %d.', $isoDayOfWeek));
        }

        return (new \DateTimeImmutable('1970-01-01 00:00:00', new \DateTimeZone('UTC')))
            ->setISODate($this->year, $this->week, $isoDayOfWeek);
    }

    /**
     * Returns Monday through Friday of this ISO week.
     *
     * @return list<\DateTimeImmutable>
     */
    public function workdays(): array
    {
        return [
            $this->monday(),
            $this->tuesday(),
            $this->wednesday(),
            $this->thursday(),
            $this->friday(),
        ];
    }

    /**
     * Returns Monday through Sunday of this ISO week.
     *
     * @return list<\DateTimeImmutable>
     */
    public function allDays(): array
    {
        return [
            $this->monday(),
            $this->tuesday(),
            $this->wednesday(),
            $this->thursday(),
            $this->friday(),
            $this->saturday(),
            $this->sunday(),
        ];
    }

    public function next(): self
    {
        return self::fromDate($this->monday()->modify('+7 days'));
    }

    public function previous(): self
    {
        return self::fromDate($this->monday()->modify('-7 days'));
    }

    public function equals(self $other): bool
    {
        return $this->year === $other->year && $this->week === $other->week;
    }

    public function format(): string
    {
        return sprintf('%04d-W%02d', $this->year, $this->week);
    }

    public function __toString(): string
    {
        return $this->format();
    }
}
