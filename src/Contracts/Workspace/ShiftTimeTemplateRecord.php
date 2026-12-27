<?php

declare(strict_types=1);

namespace App\Contracts\Workspace;

use App\SharedKernel\Domain\FacilityId;

final readonly class ShiftTimeTemplateRecord
{
    public const int MAX_TEMPLATES_PER_SCOPE = 12;
    public const int MAX_LABEL_LENGTH = 32;
    private const string ID_PATTERN = '/^[a-zA-Z0-9_-]{1,36}$/';
    private const string TIME_PATTERN = '/^(?:[01]\d|2[0-3]):[0-5]\d$/';

    public string $id;
    public string $label;
    public ?string $startTime;
    public ?string $endTime;

    public function __construct(
        string $id,
        string $label,
        public ShiftTimeTemplateMode $mode,
        ?string $startTime = null,
        ?string $endTime = null,
        public int $sortOrder = 0,
    ) {
        $trimmedId = trim($id);
        if ($trimmedId === '' || preg_match(self::ID_PATTERN, $trimmedId) !== 1) {
            throw new \InvalidArgumentException('Vorlagen-ID muss zwischen 1 und 36 Zeichen lang sein und darf nur Buchstaben, Ziffern, "-" oder "_" enthalten.');
        }

        $trimmedLabel = trim($label);
        if ($trimmedLabel === '' || mb_strlen($trimmedLabel) > self::MAX_LABEL_LENGTH) {
            throw new \InvalidArgumentException(sprintf('Vorlagenbezeichnung muss zwischen 1 und %d Zeichen lang sein.', self::MAX_LABEL_LENGTH));
        }

        if ($sortOrder < 0) {
            throw new \InvalidArgumentException('Sortierreihenfolge einer Zeitvorlage darf nicht negativ sein.');
        }

        $normalizedStart = self::normalizeOptionalTime($startTime, 'Startzeit');
        $normalizedEnd = self::normalizeOptionalTime($endTime, 'Endzeit');

        match ($mode) {
            ShiftTimeTemplateMode::StartOnly => self::assertStartOnly($normalizedStart, $normalizedEnd),
            ShiftTimeTemplateMode::EndOnly => self::assertEndOnly($normalizedStart, $normalizedEnd),
            ShiftTimeTemplateMode::FixedRange => self::assertFixedRange($normalizedStart, $normalizedEnd),
        };

        $this->id = $trimmedId;
        $this->label = $trimmedLabel;
        $this->startTime = $normalizedStart;
        $this->endTime = $normalizedEnd;
    }

    public static function csrfTokenId(FacilityId $facilityId): string
    {
        return 'schedule_time_templates_'.$facilityId->toString();
    }

    /**
     * @return array{id: string, label: string, mode: string, startTime: ?string, endTime: ?string, sortOrder: int}
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'label' => $this->label,
            'mode' => $this->mode->value,
            'startTime' => $this->startTime,
            'endTime' => $this->endTime,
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
            throw new \InvalidArgumentException('Feld "id" der Zeitvorlage fehlt oder ist kein Text.');
        }

        $rawLabel = $raw['label'] ?? null;
        if (!is_string($rawLabel)) {
            throw new \InvalidArgumentException('Feld "label" der Zeitvorlage fehlt oder ist kein Text.');
        }

        $rawMode = $raw['mode'] ?? null;
        if (!is_string($rawMode)) {
            throw new \InvalidArgumentException('Feld "mode" der Zeitvorlage fehlt oder ist kein Text.');
        }

        $mode = ShiftTimeTemplateMode::tryFrom(trim($rawMode));
        if ($mode === null) {
            throw new \InvalidArgumentException(sprintf('Ungueltiger Zeitvorlagen-Modus "%s".', $rawMode));
        }

        $rawStart = array_key_exists('startTime', $raw) ? $raw['startTime'] : ($raw['start_time'] ?? null);
        if ($rawStart !== null && !is_string($rawStart)) {
            throw new \InvalidArgumentException('Feld "startTime" muss Text (HH:MM) oder null sein.');
        }

        $rawEnd = array_key_exists('endTime', $raw) ? $raw['endTime'] : ($raw['end_time'] ?? null);
        if ($rawEnd !== null && !is_string($rawEnd)) {
            throw new \InvalidArgumentException('Feld "endTime" muss Text (HH:MM) oder null sein.');
        }

        $rawSortOrder = array_key_exists('sortOrder', $raw) ? $raw['sortOrder'] : ($raw['sort_order'] ?? 0);
        if (!is_int($rawSortOrder)) {
            throw new \InvalidArgumentException('Feld "sortOrder" muss eine Ganzzahl sein.');
        }

        return new self(
            id: $rawId,
            label: $rawLabel,
            mode: $mode,
            startTime: $rawStart,
            endTime: $rawEnd,
            sortOrder: $rawSortOrder,
        );
    }

    /**
     * @param list<self> $templates
     *
     * @return list<self>
     */
    public static function normalizeList(array $templates): array
    {
        if (count($templates) > self::MAX_TEMPLATES_PER_SCOPE) {
            throw new \InvalidArgumentException(sprintf('Es koennen maximal %d Zeitvorlagen pro Bereich gespeichert werden.', self::MAX_TEMPLATES_PER_SCOPE));
        }

        $seenIds = [];
        $normalized = [];
        foreach ($templates as $template) {
            if (isset($seenIds[$template->id])) {
                throw new \InvalidArgumentException(sprintf('Doppelte Zeitvorlagen-ID "%s".', $template->id));
            }
            $seenIds[$template->id] = true;
            $normalized[] = $template;
        }

        usort(
            $normalized,
            static fn (self $left, self $right): int => [$left->sortOrder, mb_strtolower($left->label), $left->id] <=> [$right->sortOrder, mb_strtolower($right->label), $right->id],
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
                throw new \InvalidArgumentException(sprintf('Zeitvorlage #%d ist ungueltig.', is_int($index) ? $index : 0));
            }
            $items[] = self::fromArray($entry);
        }

        return self::normalizeList($items);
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

    private static function assertStartOnly(?string $startTime, ?string $endTime): void
    {
        if ($startTime === null) {
            throw new \InvalidArgumentException('Fuer den Modus "Nur Startzeit" muss eine Startzeit im Format HH:MM angegeben werden.');
        }

        if ($endTime !== null) {
            throw new \InvalidArgumentException('Im Modus "Nur Startzeit" darf keine Endzeit angegeben werden.');
        }
    }

    private static function assertEndOnly(?string $startTime, ?string $endTime): void
    {
        if ($endTime === null) {
            throw new \InvalidArgumentException('Fuer den Modus "Nur Endzeit" muss eine Endzeit im Format HH:MM angegeben werden.');
        }

        if ($startTime !== null) {
            throw new \InvalidArgumentException('Im Modus "Nur Endzeit" darf keine Startzeit angegeben werden.');
        }
    }

    private static function assertFixedRange(?string $startTime, ?string $endTime): void
    {
        if ($startTime === null || $endTime === null) {
            throw new \InvalidArgumentException('Fuer den Modus "Fester Zeitraum" muessen Startzeit und Endzeit im Format HH:MM angegeben werden.');
        }

        if ($endTime <= $startTime) {
            throw new \InvalidArgumentException('Die Endzeit einer festen Zeitvorlage muss nach der Startzeit liegen.');
        }
    }
}
