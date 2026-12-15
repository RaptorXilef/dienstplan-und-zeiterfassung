<?php

declare(strict_types=1);

namespace App\Contracts\Workspace;

final readonly class NonFacilityDayRuleRecord
{
    public string $label;
    public ?float $externalWorkHours;

    /**
     * @var list<int>
     */
    public array $fixedWeekdays;

    /**
     * @var list<int>
     */
    public array $candidateWeekdays;

    /**
     * @param list<int> $fixedWeekdays
     * @param list<int> $candidateWeekdays
     */
    public function __construct(
        public NonFacilityDayMode $mode,
        public NonFacilityDayKind $kind,
        string $label = 'Frei',
        ?float $externalWorkHours = null,
        array $fixedWeekdays = [],
        array $candidateWeekdays = [],
        public int $daysPerWeek = 1,
    ) {
        if ($daysPerWeek < 0 || $daysPerWeek > 4) {
            throw new \InvalidArgumentException('Anzahl Nicht-Einrichtungstage pro Woche muss zwischen 0 und 4 liegen.');
        }

        $trimmedLabel = trim($label);
        if ($kind === NonFacilityDayKind::Frei) {
            $trimmedLabel = $trimmedLabel !== '' ? $trimmedLabel : 'Frei';
            $externalWorkHours = null;
        } else {
            if ($trimmedLabel === '' || mb_strlen($trimmedLabel) > 48) {
                throw new \InvalidArgumentException('Bezeichnung fuer externen Arbeitstag muss zwischen 1 und 48 Zeichen lang sein.');
            }
            if ($externalWorkHours !== null && (!is_finite($externalWorkHours) || $externalWorkHours <= 0.0 || $externalWorkHours > 12.0)) {
                throw new \InvalidArgumentException('Stundenanzahl fuer externen Arbeitstag muss groesser 0 und maximal 12,0 sein.');
            }
            if ($externalWorkHours !== null) {
                $externalWorkHours = round($externalWorkHours, 2);
            }
        }

        $normalizedFixed = self::normalizeWeekdays($fixedWeekdays, 'Feste Wochentage');
        $normalizedCandidates = self::normalizeWeekdays($candidateWeekdays, 'Auswahl-Wochentage');

        if ($daysPerWeek > 0) {
            if ($mode === NonFacilityDayMode::Fixed && count($normalizedFixed) === 0) {
                throw new \InvalidArgumentException('Fuer feste Nicht-Einrichtungstage muss mindestens ein Wochentag ausgewaehlt werden.');
            }
            if ($mode === NonFacilityDayMode::Fixed && count($normalizedFixed) !== $daysPerWeek) {
                throw new \InvalidArgumentException(sprintf('Bei festen Nicht-Einrichtungstagen muss die Anzahl ausgewaehlter Wochentage (%d) mit Tagen pro Woche (%d) uebereinstimmen.', count($normalizedFixed), $daysPerWeek));
            }
            if ($mode === NonFacilityDayMode::AutoFromSelection && count($normalizedCandidates) < $daysPerWeek) {
                throw new \InvalidArgumentException(sprintf('Fuer "Automatisch aus Auswahl" muessen mindestens %d moegliche Wochentage gewaehlt werden.', $daysPerWeek));
            }
        }

        $this->label = $trimmedLabel;
        $this->externalWorkHours = $externalWorkHours;
        $this->fixedWeekdays = $normalizedFixed;
        $this->candidateWeekdays = $normalizedCandidates;
    }

    public function matchesDayNote(?string $dayNote): bool
    {
        if ($this->kind !== NonFacilityDayKind::ExternalWorkDay || $dayNote === null) {
            return false;
        }

        $normalizedLabel = self::normalizeText($this->label);
        if ($normalizedLabel === '') {
            return false;
        }

        foreach (explode('|', $dayNote) as $segment) {
            $normalizedToken = self::normalizeText($segment);
            if ($normalizedToken !== '' && $normalizedToken === $normalizedLabel) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<int> $weekdays
     *
     * @return list<int>
     */
    private static function normalizeWeekdays(array $weekdays, string $fieldLabel): array
    {
        $unique = [];
        foreach ($weekdays as $day) {
            if ($day < 1 || $day > 5) {
                throw new \InvalidArgumentException(sprintf('%s duerfen nur Wochentage zwischen 1 (Mo) und 5 (Fr) enthalten.', $fieldLabel));
            }
            $unique[$day] = $day;
        }
        ksort($unique);

        return array_values($unique);
    }

    private static function normalizeText(string $value): string
    {
        $collapsed = (string) preg_replace('/\s+/u', ' ', trim($value));
        $lower = mb_strtolower($collapsed, 'UTF-8');

        return str_replace(['ä', 'ö', 'ü', 'ß'], ['ae', 'oe', 'ue', 'ss'], $lower);
    }
}
