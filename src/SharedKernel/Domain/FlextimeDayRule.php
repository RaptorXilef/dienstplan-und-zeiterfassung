<?php

declare(strict_types=1);

namespace App\SharedKernel\Domain;

final readonly class FlextimeDayRule
{
    public const int MAX_LABEL_LENGTH = 60;
    public const int MAX_ID_LENGTH = 64;
    public const int MIN_WEEKDAY = 1;
    public const int MAX_WEEKDAY = 5;

    /**
     * @var array<int, string>
     */
    private const array WEEKDAY_SHORT_LABELS = [
        1 => 'Mo',
        2 => 'Di',
        3 => 'Mi',
        4 => 'Do',
        5 => 'Fr',
    ];

    public string $id;
    public string $label;
    public ?int $fixedWeekday;

    /**
     * @var list<int>
     */
    public array $allowedWeekdays;

    public int $daysPerWeek;

    /**
     * @param list<int> $allowedWeekdays
     */
    public function __construct(
        string $id,
        public FlextimeDayRuleType $type,
        string $label,
        ?int $fixedWeekday = null,
        array $allowedWeekdays = [],
        int $daysPerWeek = 1,
    ) {
        $trimmedId = trim($id);
        if ($trimmedId === '' || mb_strlen($trimmedId) > self::MAX_ID_LENGTH) {
            throw new \InvalidArgumentException(sprintf('Regel-ID muss zwischen 1 und %d Zeichen lang sein.', self::MAX_ID_LENGTH));
        }

        $trimmedLabel = trim($label);
        if ($trimmedLabel === '' || mb_strlen($trimmedLabel) > self::MAX_LABEL_LENGTH) {
            throw new \InvalidArgumentException(sprintf('Gleitzeit-Bezeichnung muss zwischen 1 und %d Zeichen lang sein.', self::MAX_LABEL_LENGTH));
        }

        if (str_contains($trimmedLabel, '|')) {
            throw new \InvalidArgumentException('Die Gleitzeit-Bezeichnung darf das Zeichen "|" nicht enthalten.');
        }

        if ($type === FlextimeDayRuleType::FixedWeekday) {
            if ($fixedWeekday === null || $fixedWeekday < self::MIN_WEEKDAY || $fixedWeekday > self::MAX_WEEKDAY) {
                throw new \InvalidArgumentException('Fuer einen festen Gleitzeittag muss ein Wochentag zwischen 1 (Mo) und 5 (Fr) gewaehlt werden.');
            }
            if ($daysPerWeek !== 1) {
                throw new \InvalidArgumentException('Eine feste Gleitzeit-Regel gilt genau fuer 1 Wochentag pro Woche.');
            }
            $normalizedAllowed = [];
            $normalizedFixed = $fixedWeekday;
            $normalizedDaysPerWeek = 1;
        } else {
            $normalizedAllowed = self::normalizeWeekdays($allowedWeekdays);
            if ($normalizedAllowed === []) {
                throw new \InvalidArgumentException('Fuer eine flexible Gleitzeit-Regel muss mindestens ein moeglicher Wochentag (Mo-Fr) gewaehlt werden.');
            }
            if ($daysPerWeek < 1 || $daysPerWeek > self::MAX_WEEKDAY) {
                throw new \InvalidArgumentException('Anzahl flexibler Gleitzeittage pro Woche muss zwischen 1 und 5 liegen.');
            }
            if ($daysPerWeek > count($normalizedAllowed)) {
                throw new \InvalidArgumentException(sprintf('Die Anzahl flexibler Gleitzeittage (%d) darf die Anzahl der erlaubten Wochentage (%d) nicht ueberschreiten.', $daysPerWeek, count($normalizedAllowed)));
            }
            $normalizedFixed = null;
            $normalizedDaysPerWeek = $daysPerWeek;
        }

        $this->id = $trimmedId;
        $this->label = $trimmedLabel;
        $this->fixedWeekday = $normalizedFixed;
        $this->allowedWeekdays = $normalizedAllowed;
        $this->daysPerWeek = $normalizedDaysPerWeek;
    }

    public static function fixed(string $id, int $weekday, string $label): self
    {
        return new self(
            id: $id,
            type: FlextimeDayRuleType::FixedWeekday,
            label: $label,
            fixedWeekday: $weekday,
            allowedWeekdays: [],
            daysPerWeek: 1,
        );
    }

    /**
     * @param list<int> $allowedWeekdays
     */
    public static function flexible(string $id, array $allowedWeekdays, int $daysPerWeek, string $label): self
    {
        return new self(
            id: $id,
            type: FlextimeDayRuleType::FlexibleChoice,
            label: $label,
            fixedWeekday: null,
            allowedWeekdays: $allowedWeekdays,
            daysPerWeek: $daysPerWeek,
        );
    }

    public function isFixedWeekday(): bool
    {
        return $this->type === FlextimeDayRuleType::FixedWeekday;
    }

    public function isFlexibleChoice(): bool
    {
        return $this->type === FlextimeDayRuleType::FlexibleChoice;
    }

    public function summaryLabel(): string
    {
        if ($this->type === FlextimeDayRuleType::FixedWeekday && $this->fixedWeekday !== null) {
            return sprintf('%s: %s', self::WEEKDAY_SHORT_LABELS[$this->fixedWeekday], $this->label);
        }

        $dayLabels = array_map(
            static fn (int $day): string => self::WEEKDAY_SHORT_LABELS[$day] ?? (string) $day,
            $this->allowedWeekdays,
        );

        return sprintf(
            '%d %s aus [%s]: %s',
            $this->daysPerWeek,
            $this->daysPerWeek === 1 ? 'Tag' : 'Tage',
            implode(', ', $dayLabels),
            $this->label,
        );
    }

    /**
     * @return array{
     *     id: string,
     *     type: string,
     *     label: string,
     *     fixed_weekday: ?int,
     *     allowed_weekdays: list<int>,
     *     days_per_week: int
     * }
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type->value,
            'label' => $this->label,
            'fixed_weekday' => $this->fixedWeekday,
            'allowed_weekdays' => $this->allowedWeekdays,
            'days_per_week' => $this->daysPerWeek,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $id = is_string($data['id'] ?? null) ? $data['id'] : '';
        $rawType = is_string($data['type'] ?? null) ? $data['type'] : '';
        $type = FlextimeDayRuleType::tryFrom($rawType);
        if ($type === null) {
            throw new \InvalidArgumentException(sprintf('Unbekannter Gleitzeit-Regeltyp "%s".', $rawType));
        }

        $label = is_string($data['label'] ?? null) ? $data['label'] : '';
        $fixedWeekday = is_int($data['fixed_weekday'] ?? null)
            ? $data['fixed_weekday']
            : (is_numeric($data['fixed_weekday'] ?? null) ? (int) $data['fixed_weekday'] : null);

        $allowedWeekdays = [];
        if (is_array($data['allowed_weekdays'] ?? null)) {
            foreach ($data['allowed_weekdays'] as $rawDay) {
                if (is_int($rawDay) || (is_string($rawDay) && ctype_digit($rawDay))) {
                    $allowedWeekdays[] = (int) $rawDay;
                }
            }
        }

        $daysPerWeek = is_int($data['days_per_week'] ?? null)
            ? $data['days_per_week']
            : (is_numeric($data['days_per_week'] ?? null) ? (int) $data['days_per_week'] : 1);

        return new self(
            id: $id,
            type: $type,
            label: $label,
            fixedWeekday: $fixedWeekday,
            allowedWeekdays: $allowedWeekdays,
            daysPerWeek: $daysPerWeek,
        );
    }

    /**
     * @param list<int> $weekdays
     *
     * @return list<int>
     */
    private static function normalizeWeekdays(array $weekdays): array
    {
        $unique = [];
        foreach ($weekdays as $day) {
            if ($day < self::MIN_WEEKDAY || $day > self::MAX_WEEKDAY) {
                throw new \InvalidArgumentException('Erlaubte Gleitzeit-Wochentage muessen zwischen 1 (Mo) und 5 (Fr) liegen.');
            }
            $unique[$day] = $day;
        }
        ksort($unique);

        return array_values($unique);
    }
}
