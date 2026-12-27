<?php

declare(strict_types=1);

namespace App\Contracts\Workspace;

final readonly class EmployeeShiftAllowanceRecord
{
    public string $shiftTypeId;

    /**
     * @var list<int>
     */
    public array $allowedWeekdays;

    /**
     * @var list<int>
     */
    public array $preferredWeekdays;

    /**
     * Keyed by weekday 1..5 -> max occurrences per calendar month for this shift type.
     *
     * @var array<int, int>
     */
    public array $maxPerWeekdayInMonth;

    /**
     * @param list<int>       $allowedWeekdays      Subset of 1..5; empty list means all allowed employee weekdays
     * @param list<int>       $preferredWeekdays    Subset of 1..5; soft preference for assigning this shift type
     * @param array<int, int> $maxPerWeekdayInMonth Optional per-weekday monthly caps (weekday 1..5 => 0..5)
     */
    public function __construct(
        string $shiftTypeId,
        array $allowedWeekdays = [],
        array $preferredWeekdays = [],
        public int $minPerWeek = 0,
        public int $targetPerWeek = 0,
        public int $maxPerWeek = 5,
        public ?int $maxPerMonth = null,
        array $maxPerWeekdayInMonth = [],
        public ?int $rollingLimitCount = null,
        public ?RollingRulePeriod $rollingLimitPeriod = null,
    ) {
        $trimmedShiftTypeId = trim($shiftTypeId);
        if ($trimmedShiftTypeId === '') {
            throw new \InvalidArgumentException('Schichttyp-ID fuer Schichtfreigabe darf nicht leer sein.');
        }

        if ($this->minPerWeek < 0 || $this->minPerWeek > 7) {
            throw new \InvalidArgumentException('Mindestanzahl pro Woche muss zwischen 0 und 7 liegen.');
        }

        if ($this->targetPerWeek < 0 || $this->targetPerWeek > 7) {
            throw new \InvalidArgumentException('Zielanzahl pro Woche muss zwischen 0 und 7 liegen.');
        }

        if ($this->maxPerWeek < 0 || $this->maxPerWeek > 7) {
            throw new \InvalidArgumentException('Maximalanzahl pro Woche muss zwischen 0 und 7 liegen.');
        }

        if ($this->minPerWeek > $this->maxPerWeek) {
            throw new \InvalidArgumentException('Mindestanzahl pro Woche darf Maximalanzahl nicht ueberschreiten.');
        }

        if ($this->targetPerWeek > $this->maxPerWeek) {
            throw new \InvalidArgumentException('Zielanzahl pro Woche darf Maximalanzahl nicht ueberschreiten.');
        }

        if ($this->maxPerMonth !== null && ($this->maxPerMonth < 0 || $this->maxPerMonth > 31)) {
            throw new \InvalidArgumentException('Maximalanzahl pro Monat muss zwischen 0 und 31 liegen.');
        }

        if (($this->rollingLimitCount === null) !== ($this->rollingLimitPeriod === null)) {
            throw new \InvalidArgumentException('Rollierendes Schichtlimit und Zeitraum muessen gemeinsam angegeben werden.');
        }

        if ($this->rollingLimitCount !== null && ($this->rollingLimitCount < 0 || $this->rollingLimitCount > 365)) {
            throw new \InvalidArgumentException('Rollierendes Schichtlimit muss zwischen 0 und 365 liegen.');
        }

        $this->shiftTypeId = $trimmedShiftTypeId;
        $this->allowedWeekdays = self::normalizeWeekdays($allowedWeekdays);
        $this->preferredWeekdays = self::normalizeWeekdays($preferredWeekdays);
        $this->maxPerWeekdayInMonth = self::normalizeWeekdayMonthlyCaps($maxPerWeekdayInMonth);
    }

    public function allowsWeekday(int $dayOfWeek): bool
    {
        if ($this->maxPerWeek === 0) {
            return false;
        }

        if ($this->allowedWeekdays === []) {
            return $dayOfWeek >= 1 && $dayOfWeek <= 7;
        }

        return in_array($dayOfWeek, $this->allowedWeekdays, true);
    }

    public function prefersWeekday(int $dayOfWeek): bool
    {
        return in_array($dayOfWeek, $this->preferredWeekdays, true);
    }

    public function maxForWeekdayInMonth(int $dayOfWeek): ?int
    {
        return $this->maxPerWeekdayInMonth[$dayOfWeek] ?? null;
    }

    /**
     * @return ?array{max: int, period: RollingRulePeriod}
     */
    public function effectiveRollingLimit(): ?array
    {
        if ($this->rollingLimitCount !== null && $this->rollingLimitPeriod !== null) {
            return [
                'max' => $this->rollingLimitCount,
                'period' => $this->rollingLimitPeriod,
            ];
        }

        if ($this->maxPerMonth !== null) {
            return [
                'max' => $this->maxPerMonth,
                'period' => RollingRulePeriod::months(1),
            ];
        }

        return null;
    }

    /**
     * @param list<int> $weekdays
     *
     * @return list<int>
     */
    private static function normalizeWeekdays(array $weekdays): array
    {
        $normalized = [];
        foreach ($weekdays as $day) {
            if ($day < 1 || $day > 7) {
                throw new \InvalidArgumentException(sprintf('Wochentag "%d" muss zwischen 1 (Mo) und 7 (So) liegen.', $day));
            }
            $normalized[$day] = $day;
        }

        ksort($normalized);

        return array_values($normalized);
    }

    /**
     * @param array<int, int> $caps
     *
     * @return array<int, int>
     */
    private static function normalizeWeekdayMonthlyCaps(array $caps): array
    {
        $normalized = [];
        foreach ($caps as $day => $maxCount) {
            if ($day < 1 || $day > 7) {
                throw new \InvalidArgumentException(sprintf('Wochentag "%d" fuer Monatslimit muss zwischen 1 (Mo) und 7 (So) liegen.', $day));
            }
            if ($maxCount < 0 || $maxCount > 5) {
                throw new \InvalidArgumentException(sprintf('Wochentags-Monatslimit "%d" muss zwischen 0 und 5 liegen.', $maxCount));
            }
            $normalized[$day] = $maxCount;
        }

        ksort($normalized);

        return $normalized;
    }
}
