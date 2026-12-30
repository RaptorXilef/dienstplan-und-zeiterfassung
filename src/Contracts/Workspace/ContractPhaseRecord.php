<?php

declare(strict_types=1);

namespace App\Contracts\Workspace;

final readonly class ContractPhaseRecord
{
    public const float DISTRIBUTION_SUM_TOLERANCE = 0.05;
    public const float FLEXIBLE_POOL_MAX_UNDERAGE = 0.5;
    public const float FLEXIBLE_POOL_MAX_OVERAGE = 1.5;

    /**
     * @var array<int, float>
     */
    public array $fixedWeekdayHours;

    /**
     * @var list<float>
     */
    public array $flexibleDailyHourPool;

    /**
     * @param array<int, float> $fixedWeekdayHours
     * @param list<float>       $flexibleDailyHourPool
     */
    public function __construct(
        public string $validFrom,
        public string $validTo,
        public float $weeklyHours,
        public int $weeklyWorkDays,
        public DailyDistributionMode $distributionMode = DailyDistributionMode::Even,
        array $fixedWeekdayHours = [],
        array $flexibleDailyHourPool = [],
    ) {
        self::assertIsoDate($validFrom, 'Vertragsphase Startdatum');
        self::assertIsoDate($validTo, 'Vertragsphase Enddatum');

        if ($validFrom > $validTo) {
            throw new \InvalidArgumentException(sprintf('Vertragsphase Startdatum (%s) darf nicht nach dem Enddatum (%s) liegen.', $validFrom, $validTo));
        }

        if (!is_finite($weeklyHours) || $weeklyHours < StaffMemberRecord::MIN_WEEKLY_HOURS || $weeklyHours > StaffMemberRecord::MAX_WEEKLY_HOURS) {
            throw new \InvalidArgumentException(sprintf('Vertragsphase Wochenstunden muessen zwischen %.1f und %.1f liegen.', StaffMemberRecord::MIN_WEEKLY_HOURS, StaffMemberRecord::MAX_WEEKLY_HOURS));
        }

        if ($weeklyWorkDays < StaffMemberRecord::MIN_WEEKLY_WORK_DAYS || $weeklyWorkDays > StaffMemberRecord::MAX_WEEKLY_WORK_DAYS) {
            throw new \InvalidArgumentException(sprintf('Vertragsphase Wochenarbeitstage muessen zwischen %d und %d liegen.', StaffMemberRecord::MIN_WEEKLY_WORK_DAYS, StaffMemberRecord::MAX_WEEKLY_WORK_DAYS));
        }

        $normalizedFixed = [];
        foreach ($fixedWeekdayHours as $day => $hours) {
            if ($day < 1 || $day > 5) {
                throw new \InvalidArgumentException(sprintf('Ungueltiger Wochentag %d in fester Tagesverteilung (erlaubt: 1-5).', $day));
            }
            if (!is_finite($hours) || $hours < 0.0 || $hours > 12.0) {
                throw new \InvalidArgumentException('Tagesstunden in fester Verteilung muessen zwischen 0,0 und 12,0 liegen.');
            }
            $normalizedFixed[$day] = round($hours, 2);
        }
        ksort($normalizedFixed);

        $normalizedPool = [];
        foreach ($flexibleDailyHourPool as $hours) {
            if (!is_finite($hours) || $hours <= 0.0 || $hours > 12.0) {
                throw new \InvalidArgumentException('Tagesstunden im flexiblen Kontingent muessen groesser 0 und maximal 12,0 sein.');
            }
            $normalizedPool[] = round($hours, 2);
        }

        if ($distributionMode === DailyDistributionMode::CustomFixed) {
            if ($normalizedFixed === []) {
                throw new \InvalidArgumentException('Fuer eine feste Tagesstunden-Verteilung muessen Wochentagsstunden angegeben werden.');
            }
            $sum = array_sum($normalizedFixed);
            if (abs($sum - $weeklyHours) > self::DISTRIBUTION_SUM_TOLERANCE) {
                throw new \InvalidArgumentException(sprintf('Summe der festen Tagesstunden (%.2f h) muss den Wochenstunden (%.2f h) entsprechen.', $sum, $weeklyHours));
            }
        }

        if ($distributionMode === DailyDistributionMode::CustomFlexiblePool) {
            if ($normalizedPool === [] || count($normalizedPool) > 5) {
                throw new \InvalidArgumentException('Das flexible Tagesstunden-Kontingent muss zwischen 1 und 5 Werte enthalten.');
            }
            $sum = array_sum($normalizedPool);
            $diff = round($sum - $weeklyHours, 2);
            if ($diff < -self::FLEXIBLE_POOL_MAX_UNDERAGE || $diff > self::FLEXIBLE_POOL_MAX_OVERAGE) {
                throw new \InvalidArgumentException(sprintf('Summe der Tagesstunden-Pakete (%.2f h) weicht zu stark von den Wochenstunden (%.2f h) ab (erlaubt: -%.2f h bis +%.2f h).', $sum, $weeklyHours, self::FLEXIBLE_POOL_MAX_UNDERAGE, self::FLEXIBLE_POOL_MAX_OVERAGE));
            }
        }

        $this->fixedWeekdayHours = $normalizedFixed;
        $this->flexibleDailyHourPool = $normalizedPool;
    }

    public function coversDate(string $isoDate): bool
    {
        return $isoDate >= $this->validFrom && $isoDate <= $this->validTo;
    }

    private static function assertIsoDate(string $date, string $label): void
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            throw new \InvalidArgumentException(sprintf('%s muss im Format JJJJ-MM-TT angegeben werden.', $label));
        }

        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
            throw new \InvalidArgumentException(sprintf('%s "%s" ist kein gueltiges Kalenderdatum.', $label, $date));
        }
    }
}
