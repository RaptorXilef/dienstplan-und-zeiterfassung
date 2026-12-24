<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Domain;

use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\SharedKernel\Domain\ScheduleCodeCatalog;

/**
 * Pure, fail-closed domain formatter for "Schlicht / Aushang" weekly schedule views and PDFs.
 *
 * Privacy & DSGVO neutralization guarantees:
 * 1. Inactive days (e.g. Elternzeit, Mutterschutz, Beschaeftigungsverbot) -> always "Abwesend".
 * 2. Active approved absence badges (Urlaub, Krank, AZV, RT, Kindkrank, etc.) -> always "Abwesend".
 * 3. Planned shift blocks -> strictly "HH:MM - HH:MM" lines ONLY (all notes, codes, events,
 *    actual blocks, pause/net metrics dropped). If paired with a full-day or sensitive absence
 *    note (e.g. stale shift + Krank/Urlaub), fails closed to "Abwesend".
 * 4. No planned shift blocks + any non-empty dayNote (except pure break override "oP"/"ohne Pause")
 *    -> fails closed to "Abwesend" (covers Urlaub, Krank, KO, KA, KK, AZV, RT, BU, Fortbildung,
 *    Frei, Schule, Homeoffice, custom codes, and free-text notes).
 * 5. No blocks + no note + flextime day -> "Gleitzeit".
 * 6. Otherwise -> "-".
 */
final readonly class SimpleScheduleCellFormatter
{
    /** @var list<string> */
    private const array EXTRA_ABSENCE_NOTE_KEYWORDS = [
        'kind krank',
        'beschaeftigungsverbot',
        'mutterschutz',
        'elternzeit',
        'sonderurlaub',
        'kur',
        'reha',
        'krank',
    ];

    private AbsenceCodeCatalog $catalog;

    public function __construct(
        ?AbsenceCodeCatalog $catalog = null,
        ?ScheduleCodeCatalog $customCatalog = null,
    ) {
        $this->catalog = $customCatalog !== null
            ? new AbsenceCodeCatalog($customCatalog)
            : ($catalog ?? new AbsenceCodeCatalog());
    }

    public static function withScheduleCodeCatalog(?ScheduleCodeCatalog $customCatalog): self
    {
        return new self(customCatalog: $customCatalog);
    }

    public function formatFromRecord(
        ?DayEntryRecord $entry,
        bool $isInactiveDay = false,
        bool $hasActiveAbsenceBadge = false,
    ): SimpleScheduleCell {
        $formattedBlocks = [];
        if ($entry !== null) {
            foreach ($entry->allPlannedBlocks() as $block) {
                $formatted = $this->formatBlockRecord($block);
                if ($formatted !== null) {
                    $formattedBlocks[] = $formatted;
                }
            }
        }

        return $this->format(
            formattedPlannedBlocks: $formattedBlocks,
            dayNote: $entry?->dayNote,
            isInactiveDay: $isInactiveDay,
            hasActiveAbsenceBadge: $hasActiveAbsenceBadge,
            isFlextimeDay: $entry !== null && $entry->isFlextimeDay,
        );
    }

    /**
     * @param list<string> $formattedPlannedBlocks Valid "HH:MM - HH:MM" planned shift strings
     */
    public function format(
        array $formattedPlannedBlocks,
        ?string $dayNote = null,
        bool $isInactiveDay = false,
        bool $hasActiveAbsenceBadge = false,
        bool $isFlextimeDay = false,
    ): SimpleScheduleCell {
        // 1. Inactive employment day (never emit inactiveReason)
        if ($isInactiveDay) {
            return SimpleScheduleCell::absent();
        }

        // 2. Approved absence badge present (never emit badge label or hourlyWindow)
        if ($hasActiveAbsenceBadge) {
            return SimpleScheduleCell::absent();
        }

        $cleanBlocks = [];
        foreach ($formattedPlannedBlocks as $line) {
            $trimmedLine = trim($line);
            if ($trimmedLine !== '') {
                $cleanBlocks[] = $trimmedLine;
            }
        }

        $trimmedNote = $dayNote !== null ? trim($dayNote) : '';

        // 3. Valid planned shift blocks exist
        if ($cleanBlocks !== []) {
            // Fail-closed: full-day or sensitive absence paired with stale shift blocks -> "Abwesend"
            if ($trimmedNote !== '' && $this->isFullOrSensitiveAbsenceNote($trimmedNote)) {
                return SimpleScheduleCell::absent();
            }

            return SimpleScheduleCell::shifts($cleanBlocks);
        }

        // 4. No planned shift blocks, non-empty dayNote -> fail-closed to "Abwesend"
        // Exception: pure break-override token ("oP", "ohne Pause", "ohnePause") with no shift blocks.
        if ($trimmedNote !== '' && !$this->isPureBreakOverrideOnly($trimmedNote)) {
            return SimpleScheduleCell::absent();
        }

        // 5. Flextime day without shift blocks or absence
        if ($isFlextimeDay) {
            return SimpleScheduleCell::flextime();
        }

        // 6. Empty day
        return SimpleScheduleCell::empty();
    }

    public function formatBlockRecord(?ShiftBlockRecord $block): ?string
    {
        if ($block === null) {
            return null;
        }

        $startMinutes = ($block->startHour * 60) + $block->startMinute;
        $endMinutes = ($block->endHour * 60) + $block->endMinute;
        if ($endMinutes <= $startMinutes) {
            return null;
        }

        return sprintf(
            '%02d:%02d - %02d:%02d',
            $block->startHour,
            $block->startMinute,
            $block->endHour,
            $block->endMinute,
        );
    }

    public function isFullOrSensitiveAbsenceNote(string $dayNote): bool
    {
        if ($this->catalog->isSensitiveAbsenceNote($dayNote)) {
            return true;
        }

        if ($this->catalog->isTrueFullDayAbsence($dayNote)) {
            return true;
        }

        $category = $this->catalog->classify($dayNote);
        if (in_array(
            $category,
            [
                AbsenceCategory::NonWorkingDayTargetReduction,
                AbsenceCategory::UnpaidNoTargetReduction,
            ],
            true,
        )) {
            return true;
        }

        foreach ($this->catalog->splitTokens($dayNote) as $token) {
            $normalized = $this->catalog->normalize($token);
            foreach (self::EXTRA_ABSENCE_NOTE_KEYWORDS as $keyword) {
                if ($normalized === $keyword || preg_match('/(?:^|\b)'.preg_quote($keyword, '/').'(?:\b|$)/', $normalized) === 1) {
                    return true;
                }
            }
        }

        return false;
    }

    private function isPureBreakOverrideOnly(string $dayNote): bool
    {
        $tokens = $this->catalog->splitTokens($dayNote);
        if ($tokens === []) {
            return true;
        }

        foreach ($tokens as $token) {
            if ($this->catalog->classify($token) !== AbsenceCategory::NoBreakOverride) {
                return false;
            }
        }

        return true;
    }
}
