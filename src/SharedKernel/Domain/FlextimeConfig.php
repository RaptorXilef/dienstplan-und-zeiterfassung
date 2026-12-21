<?php

declare(strict_types=1);

namespace App\SharedKernel\Domain;

final readonly class FlextimeConfig
{
    public const int MAX_RULES = 5;
    public const int MAX_TOTAL_DAYS = 5;

    /**
     * @var list<FlextimeDayRule>
     */
    public array $rules;

    /**
     * @param list<FlextimeDayRule> $rules
     */
    public function __construct(
        public FlextimeMode $mode = FlextimeMode::FixedSchedule,
        array $rules = [],
    ) {
        if ($mode !== FlextimeMode::HybridFlextime) {
            if ($rules !== []) {
                throw new \InvalidArgumentException('Gleitzeit-Tagesregeln sind nur im Modus "Hybrid / Teil-Gleitzeit" zulaessig.');
            }
            $this->rules = [];

            return;
        }

        if ($rules === []) {
            throw new \InvalidArgumentException('Im Modus "Hybrid / Teil-Gleitzeit" muss mindestens 1 Gleitzeit-Baustein konfiguriert werden.');
        }

        if (count($rules) > self::MAX_RULES) {
            throw new \InvalidArgumentException(sprintf('Es duerfen maximal %d Gleitzeit-Bausteine pro Mitarbeitendem hinterlegt werden.', self::MAX_RULES));
        }

        $seenIds = [];
        $seenFixedWeekdays = [];
        $totalDays = 0;

        foreach ($rules as $rule) {
            if (isset($seenIds[$rule->id])) {
                throw new \InvalidArgumentException(sprintf('Doppelte Gleitzeit-Regel-ID "%s".', $rule->id));
            }
            $seenIds[$rule->id] = true;

            if ($rule->isFixedWeekday() && $rule->fixedWeekday !== null) {
                if (isset($seenFixedWeekdays[$rule->fixedWeekday])) {
                    throw new \InvalidArgumentException(sprintf('Der feste Gleitzeit-Wochentag %d darf nicht mehrfach belegt werden.', $rule->fixedWeekday));
                }
                $seenFixedWeekdays[$rule->fixedWeekday] = true;
            }

            $totalDays += $rule->daysPerWeek;
        }

        if ($totalDays > self::MAX_TOTAL_DAYS) {
            throw new \InvalidArgumentException(sprintf('Die Summe aller konfigurierten Gleitzeittage (%d) darf maximal %d Tage pro Woche betragen.', $totalDays, self::MAX_TOTAL_DAYS));
        }

        $this->rules = $rules;
    }

    public static function fixedSchedule(): self
    {
        return new self(FlextimeMode::FixedSchedule, []);
    }

    public static function fullFlextime(): self
    {
        return new self(FlextimeMode::FullFlextime, []);
    }

    /**
     * @param list<FlextimeDayRule> $rules
     */
    public static function hybrid(array $rules): self
    {
        return new self(FlextimeMode::HybridFlextime, $rules);
    }

    public function isFixedSchedule(): bool
    {
        return $this->mode === FlextimeMode::FixedSchedule;
    }

    public function isFullFlextime(): bool
    {
        return $this->mode === FlextimeMode::FullFlextime;
    }

    public function isHybridFlextime(): bool
    {
        return $this->mode === FlextimeMode::HybridFlextime;
    }

    public function fixedRuleForWeekday(int $isoDay): ?FlextimeDayRule
    {
        if (!$this->isHybridFlextime()) {
            return null;
        }

        foreach ($this->rules as $rule) {
            if ($rule->isFixedWeekday() && $rule->fixedWeekday === $isoDay) {
                return $rule;
            }
        }

        return null;
    }

    /**
     * @return list<FlextimeDayRule>
     */
    public function fixedRules(): array
    {
        return array_values(array_filter(
            $this->rules,
            static fn (FlextimeDayRule $rule): bool => $rule->isFixedWeekday(),
        ));
    }

    /**
     * @return list<FlextimeDayRule>
     */
    public function flexibleRules(): array
    {
        return array_values(array_filter(
            $this->rules,
            static fn (FlextimeDayRule $rule): bool => $rule->isFlexibleChoice(),
        ));
    }

    public function totalConfiguredFlextimeDays(): int
    {
        $total = 0;
        foreach ($this->rules as $rule) {
            $total += $rule->daysPerWeek;
        }

        return $total;
    }

    public function assertFitsWeeklyWorkDays(int $weeklyWorkDays): void
    {
        if (!$this->isHybridFlextime()) {
            return;
        }

        $configuredDays = $this->totalConfiguredFlextimeDays();
        if ($configuredDays > $weeklyWorkDays) {
            throw new \InvalidArgumentException(sprintf('Die konfigurierten Gleitzeittage (%d) duerfen die vertraglichen Wochenarbeitstage (%d) nicht ueberschreiten.', $configuredDays, $weeklyWorkDays));
        }
    }

    /**
     * @return array{
     *     mode: string,
     *     rules: list<array{
     *         id: string,
     *         type: string,
     *         label: string,
     *         fixed_weekday: ?int,
     *         allowed_weekdays: list<int>,
     *         days_per_week: int
     *     }>
     * }
     */
    public function toArray(): array
    {
        return [
            'mode' => $this->mode->value,
            'rules' => array_map(
                static fn (FlextimeDayRule $rule): array => $rule->toArray(),
                $this->rules,
            ),
        ];
    }

    /**
     * Backwards-compatible factory: missing/null/empty arrays default to FixedSchedule.
     *
     * @param array<string, mixed>|null $data
     */
    public static function fromArray(?array $data): self
    {
        if ($data === null || $data === []) {
            return self::fixedSchedule();
        }

        $rawMode = is_string($data['mode'] ?? null) ? trim($data['mode']) : '';
        $mode = FlextimeMode::tryFrom($rawMode) ?? FlextimeMode::FixedSchedule;

        if ($mode !== FlextimeMode::HybridFlextime) {
            return new self($mode, []);
        }

        $rawRules = is_array($data['rules'] ?? null) ? $data['rules'] : [];
        $rules = [];
        foreach ($rawRules as $rawRule) {
            if (!is_array($rawRule)) {
                continue;
            }
            $rules[] = FlextimeDayRule::fromArray($rawRule);
        }

        if ($rules === []) {
            return self::fixedSchedule();
        }

        return new self($mode, $rules);
    }
}
