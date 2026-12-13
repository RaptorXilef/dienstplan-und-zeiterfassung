<?php

declare(strict_types=1);

namespace App\Contracts\Workspace;

final readonly class FairnessPolicyRecord
{
    public string $earlyShiftTypeCode;
    public string $lateShiftTypeCode;
    public string $lateGapShiftTypeCode;

    /**
     * Keyed by weekday 1..5 -> facility-wide default max late shifts per calendar month on that weekday.
     *
     * @var array<int, int>
     */
    public array $defaultMaxLateShiftsPerWeekdayInMonth;

    /**
     * @param array<int, int> $defaultMaxLateShiftsPerWeekdayInMonth
     */
    public function __construct(
        public int $defaultTargetLateShiftsPerWeek = 1,
        public int $defaultMaxLateShiftsPerWeek = 2,
        public int $maxFridayLateShiftsPerRollingWeeks = 1,
        public int $fridayLateShiftRollingWindowWeeks = 4,
        string $earlyShiftTypeCode = 'fruehdienst',
        string $lateShiftTypeCode = 'spaetdienst',
        string $lateGapShiftTypeCode = 'spaetschicht',
        public bool $enforceMinRestPeriod = true,
        public bool $enforceMaxDailyWorkTime = true,
        public ?int $defaultMaxLateShiftsPerMonth = null,
        array $defaultMaxLateShiftsPerWeekdayInMonth = [],
    ) {
        if ($this->defaultTargetLateShiftsPerWeek < 0 || $this->defaultTargetLateShiftsPerWeek > 5) {
            throw new \InvalidArgumentException('Standard-Zielwert fuer Spaetdienste pro Woche muss zwischen 0 und 5 liegen.');
        }

        if ($this->defaultMaxLateShiftsPerWeek < 0 || $this->defaultMaxLateShiftsPerWeek > 5) {
            throw new \InvalidArgumentException('Standard-Maximum fuer Spaetdienste pro Woche muss zwischen 0 und 5 liegen.');
        }

        if ($this->defaultTargetLateShiftsPerWeek > $this->defaultMaxLateShiftsPerWeek) {
            throw new \InvalidArgumentException('Standard-Zielwert fuer Spaetdienste darf das Maximum nicht ueberschreiten.');
        }

        if ($this->maxFridayLateShiftsPerRollingWeeks < 0 || $this->maxFridayLateShiftsPerRollingWeeks > 12) {
            throw new \InvalidArgumentException('Max. Freitags-Spaetdienste im Zeitfenster muessen zwischen 0 und 12 liegen.');
        }

        if ($this->fridayLateShiftRollingWindowWeeks < 1 || $this->fridayLateShiftRollingWindowWeeks > 12) {
            throw new \InvalidArgumentException('Rollierendes Freitags-Zeitfenster muss zwischen 1 und 12 Wochen liegen.');
        }

        if ($this->defaultMaxLateShiftsPerMonth !== null && ($this->defaultMaxLateShiftsPerMonth < 0 || $this->defaultMaxLateShiftsPerMonth > 31)) {
            throw new \InvalidArgumentException('Standard-Maximum fuer Spaetdienste pro Monat muss zwischen 0 und 31 liegen.');
        }

        $this->earlyShiftTypeCode = trim($earlyShiftTypeCode);
        $this->lateShiftTypeCode = trim($lateShiftTypeCode);
        $this->lateGapShiftTypeCode = trim($lateGapShiftTypeCode);
        $this->defaultMaxLateShiftsPerWeekdayInMonth = self::normalizeWeekdayMonthlyCaps($defaultMaxLateShiftsPerWeekdayInMonth);
    }

    public static function default(): self
    {
        return new self();
    }

    public function defaultMaxLateShiftsForWeekdayInMonth(int $dayOfWeek): ?int
    {
        return $this->defaultMaxLateShiftsPerWeekdayInMonth[$dayOfWeek] ?? null;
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
            if ($day < 1 || $day > 5) {
                throw new \InvalidArgumentException(sprintf('Wochentag "%d" fuer Monatslimit muss zwischen 1 (Mo) und 5 (Fr) liegen.', $day));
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
