<?php

declare(strict_types=1);

namespace App\SharedKernel\Domain;

final readonly class ScheduleCodeDefinition
{
    public const int MAX_CODE_LENGTH = 32;
    public const int MAX_FULL_NAME_LENGTH = 100;
    public const int MAX_ALIAS_LENGTH = 64;
    public const string HEX_COLOR_PATTERN = '/^#[0-9A-Fa-f]{6}$/';
    public const string CSS_SLUG_PATTERN = '/^[a-z0-9_-]+$/';

    public string $id;
    public string $code;

    /** @var list<string> */
    public array $aliases;

    public string $fullName;
    public float $counterDelta;
    public float $absenceFraction;
    public ?string $textColorHex;
    public ?string $badgeBackgroundHex;

    /**
     * @param list<string> $aliases
     */
    public function __construct(
        string $id,
        string $code,
        string $fullName,
        public ScheduleCodeEffect $effect,
        public ScheduleCodeCounter $counter = ScheduleCodeCounter::None,
        float $counterDelta = 0.0,
        float $absenceFraction = 0.0,
        public bool $isSensitive = false,
        ?string $textColorHex = null,
        ?string $badgeBackgroundHex = null,
        public ScheduleCodeOrigin $origin = ScheduleCodeOrigin::Facility,
        public int $sortOrder = 0,
        public bool $isActive = true,
        array $aliases = [],
        public bool $requestableOnAbsenceHub = false,
        public bool $showInAnnualSummary = false,
    ) {
        $trimmedId = trim($id);
        if ($trimmedId === '' || mb_strlen($trimmedId) > 64) {
            throw new \InvalidArgumentException('Die Vorlagen-ID darf nicht leer sein und hoechstens 64 Zeichen lang sein.');
        }

        $trimmedCode = trim($code);
        if ($trimmedCode === '' || mb_strlen($trimmedCode) > self::MAX_CODE_LENGTH) {
            throw new \InvalidArgumentException(sprintf('Das Kuerzel muss zwischen 1 und %d Zeichen lang sein.', self::MAX_CODE_LENGTH));
        }
        if (str_contains($trimmedCode, '|')) {
            throw new \InvalidArgumentException('Das Kuerzel darf kein Pipe-Zeichen ("|") enthalten, da dieses als Trennzeichen fuer Mehrfach-Notizen dient.');
        }

        $trimmedFullName = trim($fullName);
        if ($trimmedFullName === '' || mb_strlen($trimmedFullName) > self::MAX_FULL_NAME_LENGTH) {
            throw new \InvalidArgumentException(sprintf('Der volle Name / die Bedeutung muss zwischen 1 und %d Zeichen lang sein.', self::MAX_FULL_NAME_LENGTH));
        }

        if (!is_finite($counterDelta) || $counterDelta < 0.0 || $counterDelta > 1.0) {
            throw new \InvalidArgumentException('Der Zaehler-Anteil muss zwischen 0,0 und 1,0 liegen.');
        }

        if (!is_finite($absenceFraction) || $absenceFraction < 0.0 || $absenceFraction > 1.0) {
            throw new \InvalidArgumentException('Der Abwesenheits-Anteil muss zwischen 0,0 und 1,0 liegen.');
        }

        $normalizedCode = self::normalizeToken($trimmedCode);
        if ($normalizedCode === '') {
            throw new \InvalidArgumentException('Das Kuerzel muss gueltige Zeichen enthalten.');
        }

        /** @var list<string> $cleanAliases */
        $cleanAliases = [];
        /** @var array<string, true> $seenTokens */
        $seenTokens = [$normalizedCode => true];
        foreach ($aliases as $alias) {
            $trimmedAlias = trim($alias);
            if ($trimmedAlias === '') {
                continue;
            }
            if (mb_strlen($trimmedAlias) > self::MAX_ALIAS_LENGTH) {
                throw new \InvalidArgumentException(sprintf('Ein Alias darf hoechstens %d Zeichen lang sein.', self::MAX_ALIAS_LENGTH));
            }
            if (str_contains($trimmedAlias, '|')) {
                throw new \InvalidArgumentException('Aliase duerfen kein Pipe-Zeichen ("|") enthalten.');
            }
            $normalizedAlias = self::normalizeToken($trimmedAlias);
            if ($normalizedAlias === '' || isset($seenTokens[$normalizedAlias])) {
                continue;
            }
            $seenTokens[$normalizedAlias] = true;
            $cleanAliases[] = $trimmedAlias;
        }

        $this->id = $trimmedId;
        $this->code = $trimmedCode;
        $this->aliases = $cleanAliases;
        $this->fullName = $trimmedFullName;
        $this->counterDelta = round($counterDelta, 4);
        $this->absenceFraction = round($absenceFraction, 4);
        $this->textColorHex = self::validateHexColor($textColorHex);
        $this->badgeBackgroundHex = self::validateHexColor($badgeBackgroundHex);
    }

    public static function validateHexColor(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }

        if (preg_match(self::HEX_COLOR_PATTERN, $trimmed) !== 1) {
            throw new \InvalidArgumentException(sprintf('Ungueltiger Hex-Farbwert "%s". Erwartet wird das Format #RRGGBB (z. B. #1d4ed8).', $trimmed));
        }

        return strtolower($trimmed);
    }

    public static function normalizeToken(?string $raw): string
    {
        if ($raw === null) {
            return '';
        }

        $trimmed = trim($raw);
        if ($trimmed === '') {
            return '';
        }

        $collapsed = (string) preg_replace('/\s+/u', ' ', $trimmed);
        $lower = mb_strtolower($collapsed, 'UTF-8');
        $ascii = str_replace(
            ['ä', 'ö', 'ü', 'ß'],
            ['ae', 'oe', 'ue', 'ss'],
            $lower,
        );

        $normalized = (string) preg_replace('/(?:\b|(?<=[a-z]))0[.,]25$/', '0,25', $ascii);
        $normalized = (string) preg_replace('/(?:\b|(?<=[a-z]))0[.,]50?$/', '0,50', $normalized);

        return (string) preg_replace('/(?:\b|(?<=[a-z]))0[.,]75$/', '0,75', $normalized);
    }

    /**
     * Parses comma- or semicolon-separated alias strings from form inputs.
     *
     * @return list<string>
     */
    public static function parseAliasesString(?string $raw): array
    {
        if ($raw === null || trim($raw) === '') {
            return [];
        }

        $parts = preg_split('/[,;\r\n]+/', $raw);
        if ($parts === false) {
            return [];
        }

        $aliases = [];
        foreach ($parts as $part) {
            $trimmed = trim($part);
            if ($trimmed !== '') {
                $aliases[] = $trimmed;
            }
        }

        return $aliases;
    }

    public function normalizedCode(): string
    {
        return self::normalizeToken($this->code);
    }

    /**
     * @return list<string>
     */
    public function allNormalizedTokens(): array
    {
        $tokens = [$this->normalizedCode()];
        foreach ($this->aliases as $alias) {
            $normalized = self::normalizeToken($alias);
            if ($normalized !== '') {
                $tokens[] = $normalized;
            }
        }

        return array_values(array_unique($tokens));
    }

    /**
     * Deterministic, 100% CSS-injection-safe slug for `.schedule-code-badge--<slug>`.
     */
    public function cssSlug(): string
    {
        $raw = strtolower($this->id);
        $sanitized = (string) preg_replace('/[^a-z0-9-]+/', '-', $raw);
        $sanitized = trim((string) preg_replace('/-+/', '-', $sanitized), '-');

        if ($sanitized === '') {
            $sanitized = substr(hash('sha256', $this->id), 0, 12);
        }

        $slug = str_starts_with($sanitized, 'sc-') ? $sanitized : 'sc-'.$sanitized;

        if (preg_match(self::CSS_SLUG_PATTERN, $slug) !== 1) {
            return 'sc-'.substr(hash('sha256', $this->id), 0, 12);
        }

        return $slug;
    }

    public function hasCustomColors(): bool
    {
        return $this->textColorHex !== null || $this->badgeBackgroundHex !== null;
    }

    public function aliasesCsv(): string
    {
        return implode(', ', $this->aliases);
    }

    public function effectSummaryLabel(): string
    {
        $parts = [];

        if ($this->counter !== ScheduleCodeCounter::None && $this->counterDelta > 0.0) {
            $formattedDelta = self::formatGermanFactor($this->counterDelta);
            $sign = $this->counter->isRollingAccount() ? '-' : '+';
            $parts[] = sprintf('%s %s%s', $this->counter->shortLabel(), $sign, $formattedDelta);
        }

        $effectTag = match ($this->effect) {
            ScheduleCodeEffect::HintOnly => 'Nur Hinweis',
            ScheduleCodeEffect::PaidNeutralDay => '+/- 0',
            ScheduleCodeEffect::PartialPaidAbsence => sprintf('%d %% Soll', (int) round($this->effectiveAbsenceFraction() * 100.0)),
            ScheduleCodeEffect::TargetReduction => 'Soll-Reduktion',
            ScheduleCodeEffect::NoBreakOverride => 'Ohne Pause',
        };

        $parts[] = $effectTag;

        return implode(' | ', $parts);
    }

    public function effectExplanationText(): string
    {
        $parts = [];

        if ($this->counter !== ScheduleCodeCounter::None && $this->effectiveCounterDelta() > 0.0) {
            $delta = self::formatGermanFactor($this->effectiveCounterDelta());
            $parts[] = match ($this->counter) {
                ScheduleCodeCounter::Urlaub => sprintf('Urlaubskonto: -%s Tag', $delta),
                ScheduleCodeCounter::Azv => sprintf('AZV-Konto: -%s Tag', $delta),
                ScheduleCodeCounter::Rt => sprintf('Regenerationstage: -%s Tag', $delta),
                ScheduleCodeCounter::Krank,
                ScheduleCodeCounter::KindKrank,
                ScheduleCodeCounter::KrankArbeit,
                ScheduleCodeCounter::KrankOhneAttest,
                ScheduleCodeCounter::Bildungsurlaub => sprintf('Jahreszaehler %s: +%s Tag', $this->counter->shortLabel(), $delta),
            };
        } elseif ($this->effect === ScheduleCodeEffect::HintOnly) {
            $parts[] = 'Kein Kontoabzug';
        }

        $parts[] = match ($this->effect) {
            ScheduleCodeEffect::HintOnly => 'Stundenkonto: keine Auswirkung (nur Hinweis / Badge)',
            ScheduleCodeEffect::PaidNeutralDay => 'Stundenkonto: +/- 0 h (wird als Sollzeit gutgeschrieben)',
            ScheduleCodeEffect::PartialPaidAbsence => sprintf(
                'Stundenkonto: %d %% der Tages-Sollzeit gutgeschrieben',
                (int) round($this->effectiveAbsenceFraction() * 100.0),
            ),
            ScheduleCodeEffect::TargetReduction => 'Stundenkonto: reduziert die Tages-/Wochen-Sollzeit',
            ScheduleCodeEffect::NoBreakOverride => 'Pause: kein automatischer Pausenabzug an diesem Tag',
        };

        return implode(' - ', $parts);
    }

    public function effectiveAbsenceFraction(): float
    {
        return match ($this->effect) {
            ScheduleCodeEffect::PaidNeutralDay => 1.0,
            ScheduleCodeEffect::PartialPaidAbsence => $this->absenceFraction > 0.0 ? $this->absenceFraction : 0.5,
            default => 0.0,
        };
    }

    public function effectiveCounterDelta(): float
    {
        if ($this->counter === ScheduleCodeCounter::None) {
            return 0.0;
        }

        if ($this->counterDelta > 0.0) {
            return $this->counterDelta;
        }

        return match ($this->effect) {
            ScheduleCodeEffect::PartialPaidAbsence => $this->effectiveAbsenceFraction(),
            default => 1.0,
        };
    }

    /**
     * @return array{
     *     id: string,
     *     code: string,
     *     aliases: list<string>,
     *     fullName: string,
     *     effect: string,
     *     counter: string,
     *     counterDelta: float,
     *     absenceFraction: float,
     *     isSensitive: bool,
     *     textColorHex: ?string,
     *     badgeBackgroundHex: ?string,
     *     origin: string,
     *     sortOrder: int,
     *     isActive: bool,
     *     requestableOnAbsenceHub: bool,
     *     showInAnnualSummary: bool,
     *     cssSlug: string,
     *     effectSummary: string,
     * }
     */
    public function toViewArray(): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'aliases' => $this->aliases,
            'fullName' => $this->fullName,
            'effect' => $this->effect->value,
            'counter' => $this->counter->value,
            'counterDelta' => $this->counterDelta,
            'absenceFraction' => $this->absenceFraction,
            'isSensitive' => $this->isSensitive,
            'textColorHex' => $this->textColorHex,
            'badgeBackgroundHex' => $this->badgeBackgroundHex,
            'origin' => $this->origin->value,
            'sortOrder' => $this->sortOrder,
            'isActive' => $this->isActive,
            'requestableOnAbsenceHub' => $this->requestableOnAbsenceHub,
            'showInAnnualSummary' => $this->showInAnnualSummary,
            'cssSlug' => $this->cssSlug(),
            'effectSummary' => $this->effectSummaryLabel(),
        ];
    }

    private static function formatGermanFactor(float $value): string
    {
        $rounded = round($value, 2);
        if (abs($rounded - round($rounded)) < 0.0001) {
            return (string) (int) round($rounded);
        }

        return rtrim(rtrim(str_replace('.', ',', number_format($rounded, 2, '.', '')), '0'), ',');
    }
}
