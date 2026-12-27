<?php

declare(strict_types=1);

namespace App\Contracts\Workspace;

final readonly class FairnessLimitRuleRecord
{
    public const int MAX_RULES_PER_FACILITY = 24;
    public const int MAX_LABEL_LENGTH = 80;
    private const string ID_PATTERN = '/^[a-zA-Z0-9_-]{1,36}$/';
    private const string TIME_PATTERN = '/^(?:[01]\d|2[0-3]):[0-5]\d$/';

    /** @var array<int, string> */
    private const array WEEKDAY_SHORT = [
        1 => 'Mo',
        2 => 'Di',
        3 => 'Mi',
        4 => 'Do',
        5 => 'Fr',
        6 => 'Sa',
        7 => 'So',
    ];

    public string $id;
    public string $label;
    public ?string $shiftTypeCode;
    public ?string $startTime;
    public ?string $endTime;

    /** @var list<int> */
    public array $weekdays;

    /**
     * @param list<int> $weekdays Subset of 1..7; empty list means all weekdays (Mo-So)
     */
    public function __construct(
        string $id,
        public FairnessLimitTargetMode $targetMode,
        public RollingRulePeriod $period,
        ?string $shiftTypeCode = null,
        ?string $startTime = null,
        ?string $endTime = null,
        array $weekdays = [],
        public ?int $maxMust = null,
        public ?int $maxShould = null,
        string $label = '',
    ) {
        $trimmedId = trim($id);
        if ($trimmedId === '' || preg_match(self::ID_PATTERN, $trimmedId) !== 1) {
            throw new \InvalidArgumentException('Fairness-Regel-ID muss zwischen 1 und 36 Zeichen lang sein und darf nur Buchstaben, Ziffern, "-" oder "_" enthalten.');
        }

        $trimmedLabel = trim($label);
        if (mb_strlen($trimmedLabel) > self::MAX_LABEL_LENGTH) {
            throw new \InvalidArgumentException(sprintf('Bezeichnung der Fairness-Regel darf hoechstens %d Zeichen lang sein.', self::MAX_LABEL_LENGTH));
        }

        $normalizedCode = $shiftTypeCode !== null ? trim($shiftTypeCode) : null;
        if ($normalizedCode === '') {
            $normalizedCode = null;
        }
        if ($normalizedCode !== null && mb_strlen($normalizedCode) > 64) {
            throw new \InvalidArgumentException('Schichttyp-Code darf hoechstens 64 Zeichen lang sein.');
        }

        $normalizedStart = self::normalizeOptionalTime($startTime, 'Startzeit');
        $normalizedEnd = self::normalizeOptionalTime($endTime, 'Endzeit');

        if ($this->targetMode === FairnessLimitTargetMode::ShiftType) {
            if ($normalizedCode === null) {
                throw new \InvalidArgumentException('Fuer eine Schichttyp-Regel muss ein Schichttyp ausgewaehlt werden.');
            }
            if ($normalizedStart !== null || $normalizedEnd !== null) {
                throw new \InvalidArgumentException('Bei einer Schichttyp-Regel duerfen keine manuellen Uhrzeiten angegeben werden.');
            }
        } else {
            if ($normalizedCode !== null) {
                throw new \InvalidArgumentException('Bei einer manuellen Zeitspanne darf kein Schichttyp angegeben werden.');
            }
            if ($normalizedStart === null || $normalizedEnd === null) {
                throw new \InvalidArgumentException('Fuer eine manuelle Zeitspanne muessen Startzeit und Endzeit im Format HH:MM angegeben werden.');
            }
            if ($normalizedEnd <= $normalizedStart) {
                throw new \InvalidArgumentException('Die Endzeit einer manuellen Zeitspanne muss nach der Startzeit liegen.');
            }
        }

        if ($this->maxMust === null && $this->maxShould === null) {
            throw new \InvalidArgumentException('Bitte mindestens ein Muss-Limit oder ein Soll-Limit angeben.');
        }

        if ($this->maxMust !== null && ($this->maxMust < 0 || $this->maxMust > 365)) {
            throw new \InvalidArgumentException('Muss-Limit muss zwischen 0 und 365 liegen.');
        }

        if ($this->maxShould !== null && ($this->maxShould < 0 || $this->maxShould > 365)) {
            throw new \InvalidArgumentException('Soll-Limit muss zwischen 0 und 365 liegen.');
        }

        if ($this->maxMust !== null && $this->maxShould !== null && $this->maxShould > $this->maxMust) {
            throw new \InvalidArgumentException('Soll-Limit darf das Muss-Limit nicht ueberschreiten.');
        }

        $this->id = $trimmedId;
        $this->label = $trimmedLabel;
        $this->shiftTypeCode = $normalizedCode;
        $this->startTime = $normalizedStart;
        $this->endTime = $normalizedEnd;
        $this->weekdays = self::normalizeWeekdays($weekdays);
    }

    public function matchesWeekday(int $dayOfWeek): bool
    {
        if ($this->weekdays === []) {
            return $dayOfWeek >= 1 && $dayOfWeek <= 7;
        }

        return in_array($dayOfWeek, $this->weekdays, true);
    }

    public function startMinutes(): ?int
    {
        return self::timeToMinutes($this->startTime);
    }

    public function endMinutes(): ?int
    {
        return self::timeToMinutes($this->endTime);
    }

    /**
     * @param array<string, string> $shiftTypeNamesByCode
     */
    public function summarizeGerman(array $shiftTypeNamesByCode = []): string
    {
        $targetLabel = $this->targetMode === FairnessLimitTargetMode::ShiftType
            ? ($shiftTypeNamesByCode[$this->shiftTypeCode ?? ''] ?? ($this->shiftTypeCode ?? ''))
            : sprintf('%s-%s Uhr', $this->startTime ?? '', $this->endTime ?? '');

        $daySuffix = '';
        if ($this->weekdays !== []) {
            $dayLabels = array_map(
                static fn (int $day): string => self::WEEKDAY_SHORT[$day],
                $this->weekdays,
            );
            $daySuffix = sprintf(' (%s)', implode(', ', $dayLabels));
        }

        $limits = [];
        if ($this->maxShould !== null) {
            $limits[] = sprintf('Soll %dx', $this->maxShould);
        }
        if ($this->maxMust !== null) {
            $limits[] = sprintf('Muss max. %dx', $this->maxMust);
        }

        return sprintf(
            '%s%s: %s pro %s',
            $targetLabel,
            $daySuffix,
            implode(' / ', $limits),
            $this->period->formatGerman(),
        );
    }

    /**
     * @return array{
     *     id: string,
     *     label: string,
     *     target_mode: string,
     *     shift_type_code: ?string,
     *     start_time: ?string,
     *     end_time: ?string,
     *     weekdays: list<int>,
     *     max_must: ?int,
     *     max_should: ?int,
     *     period: array{value: int, unit: string},
     * }
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'label' => $this->label,
            'target_mode' => $this->targetMode->value,
            'shift_type_code' => $this->shiftTypeCode,
            'start_time' => $this->startTime,
            'end_time' => $this->endTime,
            'weekdays' => $this->weekdays,
            'max_must' => $this->maxMust,
            'max_should' => $this->maxShould,
            'period' => $this->period->toArray(),
        ];
    }

    /**
     * @param array<mixed, mixed> $raw
     */
    public static function fromArray(array $raw): self
    {
        $rawId = $raw['id'] ?? null;
        if (!is_string($rawId)) {
            throw new \InvalidArgumentException('Feld "id" der Fairness-Regel fehlt oder ist kein Text.');
        }

        $rawMode = $raw['target_mode'] ?? null;
        if (!is_string($rawMode)) {
            throw new \InvalidArgumentException('Feld "target_mode" der Fairness-Regel fehlt oder ist kein Text.');
        }
        $targetMode = FairnessLimitTargetMode::tryFrom(trim($rawMode));
        if ($targetMode === null) {
            throw new \InvalidArgumentException(sprintf('Ungueltiger Zielmodus "%s" fuer Fairness-Regel.', $rawMode));
        }

        $rawPeriod = $raw['period'] ?? null;
        if (!is_array($rawPeriod)) {
            throw new \InvalidArgumentException('Feld "period" der Fairness-Regel fehlt oder ist kein Objekt.');
        }
        $period = RollingRulePeriod::fromArray($rawPeriod);

        $rawLabel = $raw['label'] ?? '';
        if (!is_string($rawLabel)) {
            throw new \InvalidArgumentException('Feld "label" der Fairness-Regel muss Text sein.');
        }

        $shiftTypeCode = $raw['shift_type_code'] ?? null;
        if ($shiftTypeCode !== null && !is_string($shiftTypeCode)) {
            throw new \InvalidArgumentException('Feld "shift_type_code" muss Text oder null sein.');
        }

        $startTime = $raw['start_time'] ?? null;
        if ($startTime !== null && !is_string($startTime)) {
            throw new \InvalidArgumentException('Feld "start_time" muss Text oder null sein.');
        }

        $endTime = $raw['end_time'] ?? null;
        if ($endTime !== null && !is_string($endTime)) {
            throw new \InvalidArgumentException('Feld "end_time" muss Text oder null sein.');
        }

        $weekdays = [];
        if (array_key_exists('weekdays', $raw) && $raw['weekdays'] !== null) {
            if (!is_array($raw['weekdays'])) {
                throw new \InvalidArgumentException('Feld "weekdays" muss eine Liste von Ganzzahlen sein.');
            }
            foreach ($raw['weekdays'] as $day) {
                if (!is_int($day)) {
                    throw new \InvalidArgumentException('Feld "weekdays" darf nur Ganzzahlen enthalten.');
                }
                $weekdays[] = $day;
            }
        }

        $maxMust = $raw['max_must'] ?? null;
        if ($maxMust !== null && !is_int($maxMust)) {
            throw new \InvalidArgumentException('Feld "max_must" muss eine Ganzzahl oder null sein.');
        }

        $maxShould = $raw['max_should'] ?? null;
        if ($maxShould !== null && !is_int($maxShould)) {
            throw new \InvalidArgumentException('Feld "max_should" muss eine Ganzzahl oder null sein.');
        }

        return new self(
            id: $rawId,
            targetMode: $targetMode,
            period: $period,
            shiftTypeCode: $shiftTypeCode,
            startTime: $startTime,
            endTime: $endTime,
            weekdays: $weekdays,
            maxMust: $maxMust,
            maxShould: $maxShould,
            label: $rawLabel,
        );
    }

    /**
     * @param list<self> $rules
     *
     * @return list<self>
     */
    public static function normalizeList(array $rules): array
    {
        if (count($rules) > self::MAX_RULES_PER_FACILITY) {
            throw new \InvalidArgumentException(sprintf('Es koennen maximal %d Fairness-Schichtgrenzen pro Einrichtung gespeichert werden.', self::MAX_RULES_PER_FACILITY));
        }

        $seenIds = [];
        $normalized = [];
        foreach ($rules as $rule) {
            if (isset($seenIds[$rule->id])) {
                throw new \InvalidArgumentException(sprintf('Doppelte Fairness-Regel-ID "%s".', $rule->id));
            }
            $seenIds[$rule->id] = true;
            $normalized[] = $rule;
        }

        return $normalized;
    }

    /**
     * @param array<mixed, mixed> $rawList
     *
     * @return list<self>
     */
    public static function fromArrayList(array $rawList): array
    {
        $items = [];
        foreach ($rawList as $index => $entry) {
            if (!is_array($entry)) {
                throw new \InvalidArgumentException(sprintf('Fairness-Regel #%d ist ungueltig.', is_int($index) ? $index : 0));
            }
            $items[] = self::fromArray($entry);
        }

        return self::normalizeList($items);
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

    private static function normalizeOptionalTime(?string $value, string $fieldLabel): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);
        if ($trimmed === '') {
            return null;
        }

        if (preg_match(self::TIME_PATTERN, $trimmed) !== 1) {
            throw new \InvalidArgumentException(sprintf('%s muss im Format HH:MM (00:00-23:59) angegeben werden.', $fieldLabel));
        }

        return $trimmed;
    }

    private static function timeToMinutes(?string $time): ?int
    {
        if ($time === null) {
            return null;
        }

        [$hour, $minute] = explode(':', $time);

        return ((int) $hour * 60) + (int) $minute;
    }
}
