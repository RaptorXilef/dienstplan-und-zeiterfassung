<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Domain;

use App\Contracts\TimeTracking\EmployeeUpcomingScheduleSummary;
use App\Contracts\TimeTracking\PlannedShiftPreview;
use App\Contracts\Workspace\DayEntryRecord;
use App\SharedKernel\Domain\Minutes;
use App\SharedKernel\Domain\TimeOfDay;
use App\SharedKernel\Domain\TimeRange;

/**
 * Resolves a read-only "Today & Next Planned Workday" summary for Kiosk and Time Tracking views.
 * Seamlessly crosses week and year boundaries and is weekend-aware (returns Saturday/Sunday when
 * an event shift is planned on the weekend, otherwise skips empty weekend days to Monday).
 */
final readonly class NextPlannedShiftResolver
{
    public const int DEFAULT_LOOKAHEAD_DAYS = 21;

    /** @var array<int, string> */
    private const array WEEKDAY_NAMES = [
        1 => 'Montag',
        2 => 'Dienstag',
        3 => 'Mittwoch',
        4 => 'Donnerstag',
        5 => 'Freitag',
        6 => 'Samstag',
        7 => 'Sonntag',
    ];

    public function __construct(
        private AbsenceCodeCatalog $catalog = new AbsenceCodeCatalog(),
        private BreakCalculator $breakCalculator = new BreakCalculator(),
    ) {
    }

    /**
     * @param array<string, array{dayEntry: ?DayEntryRecord, facilityDayNotice: ?string}> $daysByIsoDate
     */
    public function resolve(
        string $todayIso,
        array $daysByIsoDate,
        bool $isYouth = false,
        BreakCalculationMode $breakMode = BreakCalculationMode::MinuteExact,
        ?string $areaName = null,
        int $lookaheadDays = self::DEFAULT_LOOKAHEAD_DAYS,
    ): EmployeeUpcomingScheduleSummary {
        $todayDate = \DateTimeImmutable::createFromFormat('!Y-m-d', $todayIso, new \DateTimeZone('UTC'));
        if ($todayDate === false || $todayDate->format('Y-m-d') !== $todayIso) {
            throw new \InvalidArgumentException(sprintf('Invalid ISO date "%s".', $todayIso));
        }

        $effectiveLookahead = max(1, $lookaheadDays);
        $todayData = $daysByIsoDate[$todayIso] ?? ['dayEntry' => null, 'facilityDayNotice' => null];
        $todayPreview = $this->buildDayPreview(
            date: $todayDate,
            dayEntry: $todayData['dayEntry'],
            facilityDayNotice: $todayData['facilityDayNotice'],
            isYouth: $isYouth,
            breakMode: $breakMode,
            areaName: $areaName,
        );

        $nextWorkday = null;
        /** @var list<string> $interveningAbsences */
        $interveningAbsences = [];

        for ($offset = 1; $offset <= $effectiveLookahead; ++$offset) {
            $candidateDate = $todayDate->modify(sprintf('+%d days', $offset));
            $candidateIso = $candidateDate->format('Y-m-d');
            $candidateData = $daysByIsoDate[$candidateIso] ?? ['dayEntry' => null, 'facilityDayNotice' => null];

            $candidatePreview = $this->buildDayPreview(
                date: $candidateDate,
                dayEntry: $candidateData['dayEntry'],
                facilityDayNotice: $candidateData['facilityDayNotice'],
                isYouth: $isYouth,
                breakMode: $breakMode,
                areaName: $areaName,
            );

            if ($candidatePreview->hasWorkShift) {
                $nextWorkday = $candidatePreview;
                break;
            }

            $absenceLabel = $this->resolveInterveningAbsenceLabel(
                dayEntry: $candidateData['dayEntry'],
                facilityDayNotice: $candidateData['facilityDayNotice'],
            );
            if ($absenceLabel !== null && !in_array($absenceLabel, $interveningAbsences, true)) {
                $interveningAbsences[] = $absenceLabel;
            }
        }

        $interveningSummary = ($nextWorkday !== null && $interveningAbsences !== [])
            ? 'Dazwischen: '.implode(', ', $interveningAbsences)
            : null;

        return new EmployeeUpcomingScheduleSummary(
            today: $todayPreview,
            nextWorkday: $nextWorkday,
            interveningAbsenceSummary: $interveningSummary,
        );
    }

    private function buildDayPreview(
        \DateTimeImmutable $date,
        ?DayEntryRecord $dayEntry,
        ?string $facilityDayNotice,
        bool $isYouth,
        BreakCalculationMode $breakMode,
        ?string $areaName,
    ): PlannedShiftPreview {
        $dayOfWeek = (int) $date->format('N');
        $weekdayName = self::WEEKDAY_NAMES[$dayOfWeek];
        $formattedDate = $date->format('d.m.Y');
        $dateLabel = sprintf('%s, %s', $weekdayName, $formattedDate);

        $isFacilityFree = $this->catalog->isFacilityFreeDay($facilityDayNotice);
        $absenceCategory = $this->catalog->classify($dayEntry?->dayNote);

        /** @var list<TimeRange> $validRanges */
        $validRanges = [];
        /** @var list<string> $formattedBlocks */
        $formattedBlocks = [];

        if ($dayEntry !== null) {
            foreach ($dayEntry->allPlannedBlocks() as $block) {
                $start = new TimeOfDay($block->startHour, $block->startMinute);
                $end = new TimeOfDay($block->endHour, $block->endMinute);
                if (!$end->isAfter($start)) {
                    continue;
                }
                $range = new TimeRange($start, $end);
                $validRanges[] = $range;
                $formattedBlocks[] = sprintf('%s - %s', $start->format(), $end->format());
            }
        }

        $isNonWorkingAbsence = $isFacilityFree
            || $absenceCategory === AbsenceCategory::FullPaid
            || $absenceCategory === AbsenceCategory::UnpaidNoTargetReduction
            || $absenceCategory === AbsenceCategory::NonWorkingDayTargetReduction;

        $hasWorkShift = $validRanges !== [] && !$isNonWorkingAbsence;

        $plannedNetMinutes = 0;
        if ($hasWorkShift) {
            $grossMinutes = 0;
            foreach ($validRanges as $range) {
                $grossMinutes += $range->duration()->toInt();
            }

            $breakMinutes = $this->breakCalculator->calculate(
                firstBlock: $validRanges[0],
                secondBlock: $validRanges[1] ?? null,
                isYouth: $isYouth,
                mode: $breakMode,
                note: $dayEntry?->dayNote,
                facilityDayInfo: $facilityDayNotice,
                manualCorrection: Minutes::fromInt($dayEntry->manualBreakCorrectionMinutes ?? 0),
                additionalBlocks: array_slice($validRanges, 2),
            )->totalBreak->toInt();

            $plannedNetMinutes = max(0, $grossMinutes - $breakMinutes);
        } else {
            $formattedBlocks = [];
        }

        $statusOrNoteLabel = $this->resolveNonSensitiveStatusLabel($dayEntry, $facilityDayNotice);

        return new PlannedShiftPreview(
            dateIso: $date->format('Y-m-d'),
            weekdayName: $weekdayName,
            formattedDate: $formattedDate,
            dateLabel: $dateLabel,
            timeBlocks: $formattedBlocks,
            plannedNetMinutes: $plannedNetMinutes,
            plannedNetFormatted: Minutes::fromInt($plannedNetMinutes)->format(),
            statusOrNoteLabel: $statusOrNoteLabel,
            areaName: $areaName !== null && trim($areaName) !== '' ? trim($areaName) : null,
            hasWorkShift: $hasWorkShift,
            isWeekend: $dayOfWeek >= 6,
        );
    }

    private function resolveNonSensitiveStatusLabel(?DayEntryRecord $dayEntry, ?string $facilityDayNotice): ?string
    {
        $parts = [];

        if ($dayEntry?->dayNote !== null && trim($dayEntry->dayNote) !== '') {
            $expandedNote = $this->catalog->expandLabel($dayEntry->dayNote);
            if ($expandedNote !== '') {
                $parts[] = $expandedNote;
            }
        } elseif ($facilityDayNotice !== null && trim($facilityDayNotice) !== '') {
            $expandedNotice = $this->catalog->expandLabel($facilityDayNotice);
            if ($expandedNotice !== '') {
                $parts[] = $expandedNotice;
            }
        }

        if ($dayEntry !== null) {
            foreach ($dayEntry->dayEvents as $event) {
                // Strictly exclude privateNote on Kiosk / read-only preview.
                $publicEvent = $event->withoutPrivateNote();
                $title = trim($publicEvent->title);
                if ($title !== '' && !in_array($title, $parts, true)) {
                    $parts[] = $title;
                }
            }
        }

        if ($parts === []) {
            return null;
        }

        return implode(' - ', $parts);
    }

    private function resolveInterveningAbsenceLabel(?DayEntryRecord $dayEntry, ?string $facilityDayNotice): ?string
    {
        if ($this->catalog->isFacilityFreeDay($facilityDayNotice)) {
            $expanded = $this->catalog->expandLabel($facilityDayNotice);

            return $expanded !== '' ? $expanded : 'Feiertag';
        }

        if ($dayEntry?->dayNote === null || trim($dayEntry->dayNote) === '') {
            return null;
        }

        $category = $this->catalog->classify($dayEntry->dayNote);
        if (
            $category === null
            || $category === AbsenceCategory::NonWorkingDayTargetReduction
        ) {
            return null;
        }

        $expanded = $this->catalog->expandLabel($dayEntry->dayNote);

        return $expanded !== '' ? $expanded : null;
    }
}
