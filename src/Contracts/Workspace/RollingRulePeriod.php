<?php

declare(strict_types=1);

namespace App\Contracts\Workspace;

use App\SharedKernel\Domain\IsoWeek;

final readonly class RollingRulePeriod
{
    public function __construct(
        public int $value,
        public RollingRulePeriodUnit $unit,
    ) {
        $max = $this->unit->maxValue();
        if ($this->value < 1 || $this->value > $max) {
            throw new \InvalidArgumentException(sprintf('Zeitraum fuer %s muss zwischen 1 und %d liegen.', $this->unit->pluralLabel(), $max));
        }
    }

    public static function days(int $value): self
    {
        return new self($value, RollingRulePeriodUnit::Days);
    }

    public static function weeks(int $value): self
    {
        return new self($value, RollingRulePeriodUnit::Weeks);
    }

    public static function months(int $value): self
    {
        return new self($value, RollingRulePeriodUnit::Months);
    }

    public function formatGerman(): string
    {
        return sprintf('%d %s', $this->value, $this->unit->labelFor($this->value));
    }

    /**
     * Resolves the inclusive lookback date window ending on $referenceDate.
     *
     * @return array{start: \DateTimeImmutable, end: \DateTimeImmutable}
     */
    public function resolveWindowEndingOn(\DateTimeImmutable $referenceDate): array
    {
        $end = $referenceDate->setTime(0, 0, 0);

        if ($this->unit === RollingRulePeriodUnit::Days) {
            $start = $this->value === 1
                ? $end
                : $end->modify(sprintf('-%d days', $this->value - 1));

            return ['start' => $start, 'end' => $end];
        }

        if ($this->unit === RollingRulePeriodUnit::Weeks) {
            $startWeek = IsoWeek::fromDate($end);
            for ($step = 1; $step < $this->value; ++$step) {
                $startWeek = $startWeek->previous();
            }

            return ['start' => $startWeek->monday(), 'end' => $end];
        }

        $subtracted = self::subtractMonthsClamped($end, $this->value);
        $start = $subtracted->modify('+1 day');

        return ['start' => $start, 'end' => $end];
    }

    public function windowKey(): string
    {
        return sprintf('%d:%s', $this->value, $this->unit->value);
    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value && $this->unit === $other->unit;
    }

    /**
     * @return array{value: int, unit: string}
     */
    public function toArray(): array
    {
        return [
            'value' => $this->value,
            'unit' => $this->unit->value,
        ];
    }

    /**
     * @param array<mixed, mixed> $raw
     */
    public static function fromArray(array $raw): self
    {
        $rawValue = $raw['value'] ?? null;
        if (!is_int($rawValue)) {
            throw new \InvalidArgumentException('Feld "value" fuer den rollierenden Zeitraum muss eine Ganzzahl sein.');
        }

        $rawUnit = $raw['unit'] ?? null;
        if (!is_string($rawUnit)) {
            throw new \InvalidArgumentException('Feld "unit" fuer den rollierenden Zeitraum fehlt oder ist kein Text.');
        }

        $unit = RollingRulePeriodUnit::tryFrom(trim($rawUnit));
        if ($unit === null) {
            throw new \InvalidArgumentException(sprintf('Ungueltige Zeiteinheit "%s" (erlaubt: days, weeks, months).', $rawUnit));
        }

        return new self($rawValue, $unit);
    }

    private static function subtractMonthsClamped(\DateTimeImmutable $date, int $months): \DateTimeImmutable
    {
        $year = (int) $date->format('Y');
        $month = (int) $date->format('n');
        $day = (int) $date->format('j');

        $totalMonths = ($year * 12) + ($month - 1) - $months;
        $targetYear = intdiv($totalMonths, 12);
        $targetMonthZero = $totalMonths % 12;
        if ($targetMonthZero < 0) {
            $targetMonthZero += 12;
            --$targetYear;
        }
        $targetMonth = $targetMonthZero + 1;

        $firstOfTargetMonth = $date->setDate($targetYear, $targetMonth, 1)->setTime(0, 0, 0);
        $daysInTargetMonth = (int) $firstOfTargetMonth->format('t');
        $clampedDay = min($day, $daysInTargetMonth);

        return $firstOfTargetMonth->setDate($targetYear, $targetMonth, $clampedDay);
    }
}
