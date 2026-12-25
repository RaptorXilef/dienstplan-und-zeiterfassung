<?php

declare(strict_types=1);

namespace App\Contracts\Facility;

final readonly class OrganizationTerminology
{
    public const string DEFAULT_ORG_SINGULAR = 'Traeger';
    public const string DEFAULT_ORG_PLURAL = 'Traeger';
    public const string DEFAULT_REGION_SINGULAR = 'Regionalbuero';
    public const string DEFAULT_REGION_PLURAL = 'Regionalbueros';
    public const string DEFAULT_UNIT_SINGULAR = 'Einrichtung';
    public const string DEFAULT_UNIT_PLURAL = 'Einrichtungen';
    public const int MAX_TERM_LENGTH = 60;

    public const int LEVEL_ORG = 1;
    public const int LEVEL_REGION = 2;
    public const int LEVEL_UNIT = 3;

    public function __construct(
        public string $orgSingular = self::DEFAULT_ORG_SINGULAR,
        public string $orgPlural = self::DEFAULT_ORG_PLURAL,
        public string $regionSingular = self::DEFAULT_REGION_SINGULAR,
        public string $regionPlural = self::DEFAULT_REGION_PLURAL,
        public string $unitSingular = self::DEFAULT_UNIT_SINGULAR,
        public string $unitPlural = self::DEFAULT_UNIT_PLURAL,
    ) {
    }

    public static function default(): self
    {
        return new self();
    }

    public static function fromNullableOverrides(
        ?string $orgSingular = null,
        ?string $orgPlural = null,
        ?string $regionSingular = null,
        ?string $regionPlural = null,
        ?string $unitSingular = null,
        ?string $unitPlural = null,
    ): self {
        return new self(
            orgSingular: self::normalizeTerm($orgSingular, 'Ebene 1 (Singular)') ?? self::DEFAULT_ORG_SINGULAR,
            orgPlural: self::normalizeTerm($orgPlural, 'Ebene 1 (Plural)') ?? self::DEFAULT_ORG_PLURAL,
            regionSingular: self::normalizeTerm($regionSingular, 'Ebene 2 (Singular)') ?? self::DEFAULT_REGION_SINGULAR,
            regionPlural: self::normalizeTerm($regionPlural, 'Ebene 2 (Plural)') ?? self::DEFAULT_REGION_PLURAL,
            unitSingular: self::normalizeTerm($unitSingular, 'Ebene 3 (Singular)') ?? self::DEFAULT_UNIT_SINGULAR,
            unitPlural: self::normalizeTerm($unitPlural, 'Ebene 3 (Plural)') ?? self::DEFAULT_UNIT_PLURAL,
        );
    }

    public function withOverrides(
        ?string $orgSingular = null,
        ?string $orgPlural = null,
        ?string $regionSingular = null,
        ?string $regionPlural = null,
        ?string $unitSingular = null,
        ?string $unitPlural = null,
    ): self {
        return new self(
            orgSingular: self::normalizeTerm($orgSingular, 'Ebene 1 (Singular)') ?? $this->orgSingular,
            orgPlural: self::normalizeTerm($orgPlural, 'Ebene 1 (Plural)') ?? $this->orgPlural,
            regionSingular: self::normalizeTerm($regionSingular, 'Ebene 2 (Singular)') ?? $this->regionSingular,
            regionPlural: self::normalizeTerm($regionPlural, 'Ebene 2 (Plural)') ?? $this->regionPlural,
            unitSingular: self::normalizeTerm($unitSingular, 'Ebene 3 (Singular)') ?? $this->unitSingular,
            unitPlural: self::normalizeTerm($unitPlural, 'Ebene 3 (Plural)') ?? $this->unitPlural,
        );
    }

    public function isDefault(): bool
    {
        return $this->isOrgDefault() && $this->isRegionDefault() && $this->isUnitDefault();
    }

    public function isOrgDefault(): bool
    {
        return $this->orgSingular === self::DEFAULT_ORG_SINGULAR
            && $this->orgPlural === self::DEFAULT_ORG_PLURAL;
    }

    public function isRegionDefault(): bool
    {
        return $this->regionSingular === self::DEFAULT_REGION_SINGULAR
            && $this->regionPlural === self::DEFAULT_REGION_PLURAL;
    }

    public function isUnitDefault(): bool
    {
        return $this->unitSingular === self::DEFAULT_UNIT_SINGULAR
            && $this->unitPlural === self::DEFAULT_UNIT_PLURAL;
    }

    public function countLabel(int $count, int $level = self::LEVEL_UNIT): string
    {
        $word = match ($level) {
            self::LEVEL_ORG => $count === 1 ? $this->orgSingular : $this->orgPlural,
            self::LEVEL_REGION => $count === 1 ? $this->regionSingular : $this->regionPlural,
            default => $count === 1 ? $this->unitSingular : $this->unitPlural,
        };

        return sprintf('%d %s', $count, $word);
    }

    public function summaryLabel(): string
    {
        return sprintf('%s / %s / %s', $this->orgSingular, $this->regionSingular, $this->unitSingular);
    }

    public static function normalizeTerm(?string $value, string $fieldLabel): ?string
    {
        if ($value === null) {
            return null;
        }

        if (preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            throw new \InvalidArgumentException(sprintf('%s darf keine Steuerzeichen enthalten.', $fieldLabel));
        }

        $trimmed = trim($value);
        if ($trimmed === '') {
            return null;
        }

        if (str_contains($trimmed, '<') || str_contains($trimmed, '>')) {
            throw new \InvalidArgumentException(sprintf('%s darf keine spitzen Klammern (< oder >) enthalten.', $fieldLabel));
        }

        if (mb_strlen($trimmed) > self::MAX_TERM_LENGTH) {
            throw new \InvalidArgumentException(sprintf('%s darf hoechstens %d Zeichen lang sein.', $fieldLabel, self::MAX_TERM_LENGTH));
        }

        return $trimmed;
    }

    public static function requireTerm(string $value, string $fieldLabel): string
    {
        $normalized = self::normalizeTerm($value, $fieldLabel);
        if ($normalized === null) {
            throw new \InvalidArgumentException(sprintf('%s darf nicht leer sein.', $fieldLabel));
        }

        return $normalized;
    }

    public static function levelLabel(int $level): string
    {
        return match ($level) {
            self::LEVEL_ORG => 'Ebene 1 (Organisation / Traeger)',
            self::LEVEL_REGION => 'Ebene 2 (Region / Bereich)',
            self::LEVEL_UNIT => 'Ebene 3 (Standort / Einrichtung)',
            default => throw new \InvalidArgumentException('Die Ebene muss 1, 2 oder 3 sein.'),
        };
    }
}
