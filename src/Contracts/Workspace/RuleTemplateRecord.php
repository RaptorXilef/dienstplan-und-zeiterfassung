<?php

declare(strict_types=1);

namespace App\Contracts\Workspace;

final readonly class RuleTemplateRecord
{
    public const int MAX_TEMPLATES_PER_FACILITY = 24;
    public const int MAX_NAME_LENGTH = 40;
    public const int MAX_DESCRIPTION_LENGTH = 160;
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

    /** @var array<int, string> */
    private const array WEEKDAY_LONG = [
        1 => 'Montag',
        2 => 'Dienstag',
        3 => 'Mittwoch',
        4 => 'Donnerstag',
        5 => 'Freitag',
        6 => 'Samstag',
        7 => 'Sonntag',
    ];

    public string $id;
    public string $name;
    public ?string $description;

    /** @var list<int> */
    public array $blockedWeekdays;

    /** @var list<string> */
    public array $excludedShiftTypeIds;

    /** @var list<string> */
    public array $preferredShiftTypeIds;

    /** @var list<int> */
    public array $preferredWeekdays;

    public ?string $earliestStartTime;
    public ?string $latestEndTime;
    public ?string $maxShiftTypeId;
    public ?int $maxShiftCount;
    public ?RollingRulePeriod $maxShiftPeriod;

    /**
     * @param list<int>    $blockedWeekdays
     * @param list<string> $excludedShiftTypeIds
     * @param list<string> $preferredShiftTypeIds
     * @param list<int>    $preferredWeekdays
     */
    public function __construct(
        string $id,
        string $name,
        public RulePriority $priority,
        ?string $description = null,
        array $blockedWeekdays = [],
        array $excludedShiftTypeIds = [],
        array $preferredShiftTypeIds = [],
        array $preferredWeekdays = [],
        ?string $earliestStartTime = null,
        ?string $latestEndTime = null,
        ?string $maxShiftTypeId = null,
        ?int $maxShiftCount = null,
        ?RollingRulePeriod $maxShiftPeriod = null,
        public ?bool $allowSecondaryAreas = null,
        public int $sortOrder = 0,
    ) {
        $trimmedId = trim($id);
        if ($trimmedId === '' || preg_match(self::ID_PATTERN, $trimmedId) !== 1) {
            throw new \InvalidArgumentException('Regelvorlagen-ID muss zwischen 1 und 36 Zeichen lang sein und darf nur Buchstaben, Ziffern, "-" oder "_" enthalten.');
        }

        $trimmedName = trim($name);
        if ($trimmedName === '' || mb_strlen($trimmedName) > self::MAX_NAME_LENGTH) {
            throw new \InvalidArgumentException(sprintf('Name der Regelvorlage muss zwischen 1 und %d Zeichen lang sein.', self::MAX_NAME_LENGTH));
        }

        $normalizedDescription = $description !== null ? trim($description) : null;
        if ($normalizedDescription === '') {
            $normalizedDescription = null;
        }
        if ($normalizedDescription !== null && mb_strlen($normalizedDescription) > self::MAX_DESCRIPTION_LENGTH) {
            throw new \InvalidArgumentException(sprintf('Beschreibung der Regelvorlage darf hoechstens %d Zeichen lang sein.', self::MAX_DESCRIPTION_LENGTH));
        }

        if ($this->sortOrder < 0) {
            throw new \InvalidArgumentException('Sortierreihenfolge einer Regelvorlage darf nicht negativ sein.');
        }

        $normalizedBlockedWeekdays = self::normalizeWeekdays($blockedWeekdays);
        $normalizedPreferredWeekdays = self::normalizeWeekdays($preferredWeekdays);
        if (array_intersect($normalizedBlockedWeekdays, $normalizedPreferredWeekdays) !== []) {
            throw new \InvalidArgumentException('Ein Wochentag kann nicht gleichzeitig blockiert und bevorzugt sein.');
        }

        $normalizedExcludedShiftTypes = self::normalizeStringIds($excludedShiftTypeIds);
        $normalizedPreferredShiftTypes = self::normalizeStringIds($preferredShiftTypeIds);
        if (array_intersect($normalizedExcludedShiftTypes, $normalizedPreferredShiftTypes) !== []) {
            throw new \InvalidArgumentException('Ein Schichttyp kann nicht gleichzeitig ausgeschlossen und bevorzugt sein.');
        }

        $normalizedEarliest = self::normalizeOptionalTime($earliestStartTime, 'Fruehester Beginn');
        $normalizedLatest = self::normalizeOptionalTime($latestEndTime, 'Spaetestes Ende');
        if ($normalizedEarliest !== null && $normalizedLatest !== null && $normalizedLatest <= $normalizedEarliest) {
            throw new \InvalidArgumentException('Spaetestes Ende muss nach dem fruehesten Beginn liegen.');
        }

        $normalizedMaxShiftTypeId = ($maxShiftTypeId !== null && trim($maxShiftTypeId) !== '')
            ? trim($maxShiftTypeId)
            : null;
        $hasAnyMaxLimit = $normalizedMaxShiftTypeId !== null || $maxShiftCount !== null || $maxShiftPeriod !== null;
        if ($hasAnyMaxLimit) {
            if ($normalizedMaxShiftTypeId === null || $maxShiftCount === null || $maxShiftPeriod === null) {
                throw new \InvalidArgumentException('Fuer ein rollierendes Schichtlimit muessen Schichttyp, Maximalanzahl und Zeitraum gemeinsam angegeben werden.');
            }
            if ($maxShiftCount < 0 || $maxShiftCount > 365) {
                throw new \InvalidArgumentException('Maximalanzahl fuer ein rollierendes Schichtlimit muss zwischen 0 und 365 liegen.');
            }
        }

        $hasAnyEffect = $normalizedBlockedWeekdays !== []
            || $normalizedExcludedShiftTypes !== []
            || $normalizedPreferredShiftTypes !== []
            || $normalizedPreferredWeekdays !== []
            || $normalizedEarliest !== null
            || $normalizedLatest !== null
            || $hasAnyMaxLimit
            || $this->allowSecondaryAreas !== null;

        if (!$hasAnyEffect) {
            throw new \InvalidArgumentException('Bitte mindestens eine Regelwirkung fuer die Regelvorlage festlegen.');
        }

        $this->id = $trimmedId;
        $this->name = $trimmedName;
        $this->description = $normalizedDescription;
        $this->blockedWeekdays = $normalizedBlockedWeekdays;
        $this->excludedShiftTypeIds = $normalizedExcludedShiftTypes;
        $this->preferredShiftTypeIds = $normalizedPreferredShiftTypes;
        $this->preferredWeekdays = $normalizedPreferredWeekdays;
        $this->earliestStartTime = $normalizedEarliest;
        $this->latestEndTime = $normalizedLatest;
        $this->maxShiftTypeId = $normalizedMaxShiftTypeId;
        $this->maxShiftCount = $maxShiftCount;
        $this->maxShiftPeriod = $maxShiftPeriod;
    }

    /**
     * Generates a plain-German summary of all configured rule effects.
     *
     * @param array<string, string> $shiftTypeNamesById
     */
    public function summarizeGerman(array $shiftTypeNamesById = []): string
    {
        $parts = [];

        if ($this->excludedShiftTypeIds !== []) {
            $names = array_map(
                static fn (string $id): string => $shiftTypeNamesById[$id] ?? $id,
                $this->excludedShiftTypeIds,
            );
            $parts[] = 'Kein '.implode(', ', $names);
        }

        if ($this->maxShiftTypeId !== null && $this->maxShiftCount !== null && $this->maxShiftPeriod !== null) {
            $shiftLabel = $shiftTypeNamesById[$this->maxShiftTypeId] ?? $this->maxShiftTypeId;
            $parts[] = sprintf(
                'Hoechstens %dx %s in %s',
                $this->maxShiftCount,
                $shiftLabel,
                $this->maxShiftPeriod->formatGerman(),
            );
        }

        if ($this->blockedWeekdays !== []) {
            if (count($this->blockedWeekdays) === 1) {
                $dayName = self::WEEKDAY_LONG[$this->blockedWeekdays[0]];
                $parts[] = $this->priority === RulePriority::Must
                    ? sprintf('%s frei (nicht einplanen)', $dayName)
                    : sprintf('%s moeglichst frei', $dayName);
            } else {
                $dayLabels = array_map(
                    static fn (int $day): string => self::WEEKDAY_SHORT[$day],
                    $this->blockedWeekdays,
                );
                $parts[] = $this->priority === RulePriority::Must
                    ? sprintf('%s nicht einplanen', implode(', ', $dayLabels))
                    : sprintf('%s moeglichst frei', implode(', ', $dayLabels));
            }
        }

        if ($this->earliestStartTime !== null && $this->latestEndTime !== null) {
            $parts[] = sprintf('Arbeitszeit %s-%s Uhr', $this->earliestStartTime, $this->latestEndTime);
        } elseif ($this->earliestStartTime !== null) {
            $parts[] = sprintf('Fruehestens ab %s Uhr', $this->earliestStartTime);
        } elseif ($this->latestEndTime !== null) {
            $parts[] = sprintf('Spaetestens bis %s Uhr', $this->latestEndTime);
        }

        if ($this->preferredShiftTypeIds !== []) {
            $names = array_map(
                static fn (string $id): string => $shiftTypeNamesById[$id] ?? $id,
                $this->preferredShiftTypeIds,
            );
            $parts[] = 'Bevorzugt '.implode(', ', $names);
        }

        if ($this->preferredWeekdays !== []) {
            $dayLabels = array_map(
                static fn (int $day): string => self::WEEKDAY_SHORT[$day],
                $this->preferredWeekdays,
            );
            $parts[] = sprintf('Bevorzugt %s', implode(', ', $dayLabels));
        }

        if ($this->allowSecondaryAreas === false) {
            $parts[] = 'Keine Ausleihe in Zweitbereiche';
        } elseif ($this->allowSecondaryAreas === true) {
            $parts[] = 'Ausleihe in Zweitbereiche erlaubt';
        }

        return implode(' | ', $parts);
    }

    /**
     * @return array{
     *     id: string,
     *     name: string,
     *     priority: string,
     *     description: ?string,
     *     blockedWeekdays: list<int>,
     *     excludedShiftTypeIds: list<string>,
     *     preferredShiftTypeIds: list<string>,
     *     preferredWeekdays: list<int>,
     *     earliestStartTime: ?string,
     *     latestEndTime: ?string,
     *     maxShiftTypeId: ?string,
     *     maxShiftCount: ?int,
     *     maxShiftPeriod: ?array{value: int, unit: string},
     *     allowSecondaryAreas: ?bool,
     *     sortOrder: int,
     * }
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'priority' => $this->priority->value,
            'description' => $this->description,
            'blockedWeekdays' => $this->blockedWeekdays,
            'excludedShiftTypeIds' => $this->excludedShiftTypeIds,
            'preferredShiftTypeIds' => $this->preferredShiftTypeIds,
            'preferredWeekdays' => $this->preferredWeekdays,
            'earliestStartTime' => $this->earliestStartTime,
            'latestEndTime' => $this->latestEndTime,
            'maxShiftTypeId' => $this->maxShiftTypeId,
            'maxShiftCount' => $this->maxShiftCount,
            'maxShiftPeriod' => $this->maxShiftPeriod?->toArray(),
            'allowSecondaryAreas' => $this->allowSecondaryAreas,
            'sortOrder' => $this->sortOrder,
        ];
    }

    /**
     * @param array<mixed, mixed> $raw
     */
    public static function fromArray(array $raw): self
    {
        $rawId = $raw['id'] ?? null;
        if (!is_string($rawId)) {
            throw new \InvalidArgumentException('Feld "id" der Regelvorlage fehlt oder ist kein Text.');
        }

        $rawName = $raw['name'] ?? null;
        if (!is_string($rawName)) {
            throw new \InvalidArgumentException('Feld "name" der Regelvorlage fehlt oder ist kein Text.');
        }

        $rawPriority = $raw['priority'] ?? null;
        if (!is_string($rawPriority)) {
            throw new \InvalidArgumentException('Feld "priority" der Regelvorlage fehlt oder ist kein Text.');
        }
        $priority = RulePriority::tryFrom(trim($rawPriority));
        if ($priority === null) {
            throw new \InvalidArgumentException(sprintf('Ungueltige Regel-Prioritaet "%s".', $rawPriority));
        }

        $rawDescription = $raw['description'] ?? null;
        if ($rawDescription !== null && !is_string($rawDescription)) {
            throw new \InvalidArgumentException('Feld "description" der Regelvorlage muss Text oder null sein.');
        }

        $blockedWeekdays = self::extractIntList($raw, 'blockedWeekdays');
        $preferredWeekdays = self::extractIntList($raw, 'preferredWeekdays');
        $excludedShiftTypeIds = self::extractStringList($raw, 'excludedShiftTypeIds');
        $preferredShiftTypeIds = self::extractStringList($raw, 'preferredShiftTypeIds');

        $earliestStartTime = self::extractOptionalString($raw, 'earliestStartTime');
        $latestEndTime = self::extractOptionalString($raw, 'latestEndTime');
        $maxShiftTypeId = self::extractOptionalString($raw, 'maxShiftTypeId');

        $maxShiftCount = $raw['maxShiftCount'] ?? null;
        if ($maxShiftCount !== null && !is_int($maxShiftCount)) {
            throw new \InvalidArgumentException('Feld "maxShiftCount" muss eine Ganzzahl oder null sein.');
        }

        $maxShiftPeriod = null;
        if (array_key_exists('maxShiftPeriod', $raw) && $raw['maxShiftPeriod'] !== null) {
            if (!is_array($raw['maxShiftPeriod'])) {
                throw new \InvalidArgumentException('Feld "maxShiftPeriod" muss ein Objekt oder null sein.');
            }
            $maxShiftPeriod = RollingRulePeriod::fromArray($raw['maxShiftPeriod']);
        }

        $allowSecondaryAreas = $raw['allowSecondaryAreas'] ?? null;
        if ($allowSecondaryAreas !== null && !is_bool($allowSecondaryAreas)) {
            throw new \InvalidArgumentException('Feld "allowSecondaryAreas" muss ein Wahrheitswert oder null sein.');
        }

        $sortOrder = $raw['sortOrder'] ?? 0;
        if (!is_int($sortOrder)) {
            throw new \InvalidArgumentException('Feld "sortOrder" muss eine Ganzzahl sein.');
        }

        return new self(
            id: $rawId,
            name: $rawName,
            priority: $priority,
            description: $rawDescription,
            blockedWeekdays: $blockedWeekdays,
            excludedShiftTypeIds: $excludedShiftTypeIds,
            preferredShiftTypeIds: $preferredShiftTypeIds,
            preferredWeekdays: $preferredWeekdays,
            earliestStartTime: $earliestStartTime,
            latestEndTime: $latestEndTime,
            maxShiftTypeId: $maxShiftTypeId,
            maxShiftCount: $maxShiftCount,
            maxShiftPeriod: $maxShiftPeriod,
            allowSecondaryAreas: $allowSecondaryAreas,
            sortOrder: $sortOrder,
        );
    }

    /**
     * @param list<self> $templates
     *
     * @return list<self>
     */
    public static function normalizeList(array $templates): array
    {
        if (count($templates) > self::MAX_TEMPLATES_PER_FACILITY) {
            throw new \InvalidArgumentException(sprintf('Es koennen maximal %d Regelvorlagen pro Einrichtung gespeichert werden.', self::MAX_TEMPLATES_PER_FACILITY));
        }

        $seenIds = [];
        $normalized = [];
        foreach ($templates as $template) {
            if (isset($seenIds[$template->id])) {
                throw new \InvalidArgumentException(sprintf('Doppelte Regelvorlagen-ID "%s".', $template->id));
            }
            $seenIds[$template->id] = true;
            $normalized[] = $template;
        }

        usort(
            $normalized,
            static fn (self $left, self $right): int => [$left->sortOrder, mb_strtolower($left->name), $left->id] <=> [$right->sortOrder, mb_strtolower($right->name), $right->id],
        );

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
                throw new \InvalidArgumentException(sprintf('Regelvorlage #%d ist ungueltig.', is_int($index) ? $index : 0));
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

    /**
     * @param list<string> $ids
     *
     * @return list<string>
     */
    private static function normalizeStringIds(array $ids): array
    {
        $normalized = [];
        foreach ($ids as $id) {
            $trimmed = trim($id);
            if ($trimmed !== '') {
                $normalized[$trimmed] = $trimmed;
            }
        }

        return array_values($normalized);
    }

    private static function normalizeOptionalTime(?string $value, string $label): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);
        if ($trimmed === '') {
            return null;
        }

        if (preg_match(self::TIME_PATTERN, $trimmed) !== 1) {
            throw new \InvalidArgumentException(sprintf('%s muss im Format HH:MM (00:00-23:59) angegeben werden.', $label));
        }

        return $trimmed;
    }

    /**
     * @param array<mixed, mixed> $raw
     *
     * @return list<int>
     */
    private static function extractIntList(array $raw, string $key): array
    {
        if (!array_key_exists($key, $raw) || $raw[$key] === null) {
            return [];
        }
        if (!is_array($raw[$key])) {
            throw new \InvalidArgumentException(sprintf('Feld "%s" muss eine Liste von Ganzzahlen sein.', $key));
        }
        $result = [];
        foreach ($raw[$key] as $item) {
            if (!is_int($item)) {
                throw new \InvalidArgumentException(sprintf('Feld "%s" darf nur Ganzzahlen enthalten.', $key));
            }
            $result[] = $item;
        }

        return $result;
    }

    /**
     * @param array<mixed, mixed> $raw
     *
     * @return list<string>
     */
    private static function extractStringList(array $raw, string $key): array
    {
        if (!array_key_exists($key, $raw) || $raw[$key] === null) {
            return [];
        }
        if (!is_array($raw[$key])) {
            throw new \InvalidArgumentException(sprintf('Feld "%s" muss eine Liste von Texten sein.', $key));
        }
        $result = [];
        foreach ($raw[$key] as $item) {
            if (!is_string($item)) {
                throw new \InvalidArgumentException(sprintf('Feld "%s" darf nur Texte enthalten.', $key));
            }
            $result[] = $item;
        }

        return $result;
    }

    /**
     * @param array<mixed, mixed> $raw
     */
    private static function extractOptionalString(array $raw, string $key): ?string
    {
        if (!array_key_exists($key, $raw) || $raw[$key] === null) {
            return null;
        }
        if (!is_string($raw[$key])) {
            throw new \InvalidArgumentException(sprintf('Feld "%s" muss Text oder null sein.', $key));
        }

        return $raw[$key];
    }
}
