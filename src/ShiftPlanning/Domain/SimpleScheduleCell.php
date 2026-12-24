<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Domain;

/**
 * Immutable, privacy-safe cell projection for "Schlicht / Aushang" views and PDFs.
 *
 * Strictly contains ONLY planned shift time lines ("HH:MM - HH:MM"), or one of the
 * neutral labels ("Abwesend", "Gleitzeit", "-"). Never carries absence reasons, notes,
 * break/net/target/overtime metrics, or custom code labels.
 */
final readonly class SimpleScheduleCell
{
    public const string KIND_SHIFTS = 'shifts';
    public const string KIND_ABSENT = 'absent';
    public const string KIND_FLEXTIME = 'flextime';
    public const string KIND_EMPTY = 'empty';

    public const string ABSENT_LABEL = 'Abwesend';
    public const string FLEXTIME_LABEL = 'Gleitzeit';
    public const string EMPTY_LABEL = '-';

    /**
     * @param list<string> $shiftLines
     */
    private function __construct(
        public string $kind,
        public array $shiftLines,
        public string $label,
    ) {
    }

    /**
     * @param list<string> $shiftLines
     */
    public static function shifts(array $shiftLines): self
    {
        return new self(
            kind: self::KIND_SHIFTS,
            shiftLines: $shiftLines,
            label: '',
        );
    }

    public static function absent(): self
    {
        return new self(
            kind: self::KIND_ABSENT,
            shiftLines: [],
            label: self::ABSENT_LABEL,
        );
    }

    public static function flextime(): self
    {
        return new self(
            kind: self::KIND_FLEXTIME,
            shiftLines: [],
            label: self::FLEXTIME_LABEL,
        );
    }

    public static function empty(): self
    {
        return new self(
            kind: self::KIND_EMPTY,
            shiftLines: [],
            label: self::EMPTY_LABEL,
        );
    }

    public function hasShifts(): bool
    {
        return $this->kind === self::KIND_SHIFTS && $this->shiftLines !== [];
    }

    public function isAbsent(): bool
    {
        return $this->kind === self::KIND_ABSENT;
    }

    public function isFlextime(): bool
    {
        return $this->kind === self::KIND_FLEXTIME;
    }

    public function isEmpty(): bool
    {
        return $this->kind === self::KIND_EMPTY;
    }
}
