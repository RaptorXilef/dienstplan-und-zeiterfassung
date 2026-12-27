<?php

declare(strict_types=1);

namespace App\Contracts\Workspace;

final readonly class FairnessPolicyRecord
{
    public string $earlyShiftTypeCode;
    public string $lateShiftTypeCode;
    public string $lateGapShiftTypeCode;

    /**
     * Keyed by weekday 1..7 -> facility-wide default max late shifts per calendar month on that weekday.
     *
     * @var array<int, int>
     */
    public array $defaultMaxLateShiftsPerWeekdayInMonth;

    /**
     * Unified shift-limit rules (null = legacy mode, synthesized via effectiveLimitRules()).
     *
     * @var ?list<FairnessLimitRuleRecord>
     */
    public ?array $limitRules;

    /**
     * @param array<int, int>                $defaultMaxLateShiftsPerWeekdayInMonth
     * @param ?list<FairnessLimitRuleRecord> $limitRules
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
        public ?int $defaultMaxEarlyShifts = null,
        public ?RollingRulePeriod $defaultEarlyShiftPeriod = null,
        public ?int $defaultMaxLateShiftsLimit = null,
        public ?RollingRulePeriod $defaultLateShiftPeriod = null,
        public ?RollingRulePeriod $fridayLateShiftPeriod = null,
        ?array $limitRules = null,
    ) {
        if ($this->defaultTargetLateShiftsPerWeek < 0 || $this->defaultTargetLateShiftsPerWeek > 7) {
            throw new \InvalidArgumentException('Standard-Zielwert fuer Spaetdienste pro Woche muss zwischen 0 und 7 liegen.');
        }

        if ($this->defaultMaxLateShiftsPerWeek < 0 || $this->defaultMaxLateShiftsPerWeek > 7) {
            throw new \InvalidArgumentException('Standard-Maximum fuer Spaetdienste pro Woche muss zwischen 0 und 7 liegen.');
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

        if (($this->defaultMaxEarlyShifts === null) !== ($this->defaultEarlyShiftPeriod === null)) {
            throw new \InvalidArgumentException('Standard-Fruehdienst-Limit und Zeitraum muessen gemeinsam angegeben werden.');
        }

        if ($this->defaultMaxEarlyShifts !== null && ($this->defaultMaxEarlyShifts < 0 || $this->defaultMaxEarlyShifts > 365)) {
            throw new \InvalidArgumentException('Standard-Maximum fuer Fruehdienste im Zeitraum muss zwischen 0 und 365 liegen.');
        }

        if (($this->defaultMaxLateShiftsLimit === null) !== ($this->defaultLateShiftPeriod === null)) {
            throw new \InvalidArgumentException('Standard-Spaetdienst-Limit und Zeitraum muessen gemeinsam angegeben werden.');
        }

        if ($this->defaultMaxLateShiftsLimit !== null && ($this->defaultMaxLateShiftsLimit < 0 || $this->defaultMaxLateShiftsLimit > 365)) {
            throw new \InvalidArgumentException('Standard-Maximum fuer Spaetdienste im Zeitraum muss zwischen 0 und 365 liegen.');
        }

        $this->earlyShiftTypeCode = trim($earlyShiftTypeCode);
        $this->lateShiftTypeCode = trim($lateShiftTypeCode);
        $this->lateGapShiftTypeCode = trim($lateGapShiftTypeCode);
        $this->defaultMaxLateShiftsPerWeekdayInMonth = self::normalizeWeekdayMonthlyCaps($defaultMaxLateShiftsPerWeekdayInMonth);
        $this->limitRules = $limitRules !== null ? FairnessLimitRuleRecord::normalizeList($limitRules) : null;
    }

    public static function default(): self
    {
        return new self();
    }

    /**
     * Returns unified shift-limit rules, deterministically synthesizing legacy fields when unset.
     *
     * @return list<FairnessLimitRuleRecord>
     */
    public function effectiveLimitRules(): array
    {
        if ($this->limitRules !== null) {
            return $this->limitRules;
        }

        $rules = [];
        if ($this->lateShiftTypeCode !== '') {
            $rules[] = new FairnessLimitRuleRecord(
                id: 'legacy-late-weekly',
                targetMode: FairnessLimitTargetMode::ShiftType,
                period: RollingRulePeriod::weeks(1),
                shiftTypeCode: $this->lateShiftTypeCode,
                maxMust: $this->defaultMaxLateShiftsPerWeek,
                maxShould: $this->defaultTargetLateShiftsPerWeek,
                label: 'Spaetdienste pro Woche',
            );

            $rules[] = new FairnessLimitRuleRecord(
                id: 'legacy-friday-late',
                targetMode: FairnessLimitTargetMode::ShiftType,
                period: $this->effectiveFridayLatePeriod(),
                shiftTypeCode: $this->lateShiftTypeCode,
                weekdays: [5],
                maxMust: null,
                maxShould: $this->maxFridayLateShiftsPerRollingWeeks,
                label: 'Freitags-Spaetdienste',
            );

            $lateRolling = $this->effectiveLateShiftRollingLimit();
            if ($lateRolling !== null) {
                $rules[] = new FairnessLimitRuleRecord(
                    id: 'legacy-late-rolling',
                    targetMode: FairnessLimitTargetMode::ShiftType,
                    period: $lateRolling['period'],
                    shiftTypeCode: $this->lateShiftTypeCode,
                    maxMust: $lateRolling['max'],
                    maxShould: null,
                    label: 'Spaetdienste im Zeitraum',
                );
            }

            foreach ($this->defaultMaxLateShiftsPerWeekdayInMonth as $weekday => $cap) {
                $rules[] = new FairnessLimitRuleRecord(
                    id: sprintf('legacy-late-weekday-%d', $weekday),
                    targetMode: FairnessLimitTargetMode::ShiftType,
                    period: RollingRulePeriod::months(1),
                    shiftTypeCode: $this->lateShiftTypeCode,
                    weekdays: [$weekday],
                    maxMust: $cap,
                    maxShould: null,
                );
            }
        }

        $earlyRolling = $this->effectiveEarlyShiftRollingLimit();
        if ($earlyRolling !== null && $this->earlyShiftTypeCode !== '') {
            $rules[] = new FairnessLimitRuleRecord(
                id: 'legacy-early-rolling',
                targetMode: FairnessLimitTargetMode::ShiftType,
                period: $earlyRolling['period'],
                shiftTypeCode: $this->earlyShiftTypeCode,
                maxMust: $earlyRolling['max'],
                maxShould: null,
                label: 'Fruehdienste im Zeitraum',
            );
        }

        return $rules;
    }

    public function defaultMaxLateShiftsForWeekdayInMonth(int $dayOfWeek): ?int
    {
        return $this->defaultMaxLateShiftsPerWeekdayInMonth[$dayOfWeek] ?? null;
    }

    /**
     * @return ?array{max: int, period: RollingRulePeriod}
     */
    public function effectiveEarlyShiftRollingLimit(): ?array
    {
        if ($this->defaultMaxEarlyShifts === null || $this->defaultEarlyShiftPeriod === null) {
            return null;
        }

        return [
            'max' => $this->defaultMaxEarlyShifts,
            'period' => $this->defaultEarlyShiftPeriod,
        ];
    }

    /**
     * @return ?array{max: int, period: RollingRulePeriod}
     */
    public function effectiveLateShiftRollingLimit(): ?array
    {
        if ($this->defaultMaxLateShiftsLimit !== null && $this->defaultLateShiftPeriod !== null) {
            return [
                'max' => $this->defaultMaxLateShiftsLimit,
                'period' => $this->defaultLateShiftPeriod,
            ];
        }

        if ($this->defaultMaxLateShiftsPerMonth !== null) {
            return [
                'max' => $this->defaultMaxLateShiftsPerMonth,
                'period' => RollingRulePeriod::months(1),
            ];
        }

        return null;
    }

    public function effectiveFridayLatePeriod(): RollingRulePeriod
    {
        return $this->fridayLateShiftPeriod ?? RollingRulePeriod::weeks($this->fridayLateShiftRollingWindowWeeks);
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
