<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Domain;

use App\Contracts\Workspace\WorkspaceSnapshot;
use App\SharedKernel\Domain\IsoWeek;
use App\ShiftPlanning\Domain\AbsenceCodeCatalog;

final readonly class WorkdayRangeExpander
{
    public const int MAX_RANGE_DAYS = 366;

    public function __construct(
        private AbsenceCodeCatalog $absenceCatalog = new AbsenceCodeCatalog(),
    ) {
    }

    /**
     * Expands [startDateIso..endDateIso] into Mo-Fr workdays grouped by ISO (year, weekNumber, weekday 1..5),
     * skipping weekends and facility-wide Feiertag/Frei days.
     *
     * @param array<int, array<int, array<int, string>>> $facilityDayNoticesByYearWeek keyed by isoYear -> weekNumber -> dayOfWeek (1..5)
     *
     * @return list<WorkdaySlot>
     */
    public function expand(
        string $startDateIso,
        string $endDateIso,
        array $facilityDayNoticesByYearWeek = [],
    ): array {
        $start = self::parseIsoDate($startDateIso, 'Startdatum');
        $end = self::parseIsoDate($endDateIso, 'Enddatum');

        if ($end < $start) {
            throw new \InvalidArgumentException('Das Enddatum darf nicht vor dem Startdatum liegen.');
        }

        $totalDays = (int) $start->diff($end)->days + 1;
        if ($totalDays > self::MAX_RANGE_DAYS) {
            throw new \InvalidArgumentException(sprintf('Der Zeitraum darf maximal %d Tage umfassen.', self::MAX_RANGE_DAYS));
        }

        $slots = [];
        $current = $start;
        while ($current <= $end) {
            $dayOfWeek = (int) $current->format('N');
            if ($dayOfWeek <= 5) {
                $isoWeek = IsoWeek::fromDate($current);
                $facilityNotice = $facilityDayNoticesByYearWeek[$isoWeek->year][$isoWeek->week][$dayOfWeek] ?? null;

                if (!$this->absenceCatalog->isFacilityFreeDay($facilityNotice)) {
                    $slots[] = new WorkdaySlot(
                        dateIso: $current->format('Y-m-d'),
                        isoYear: $isoWeek->year,
                        weekNumber: $isoWeek->week,
                        dayOfWeek: $dayOfWeek,
                    );
                }
            }

            $current = $current->modify('+1 day');
        }

        return $slots;
    }

    /**
     * Extracts all distinct ISO planning years touched by [startDateIso..endDateIso].
     *
     * @return list<int>
     */
    public function resolveIsoYears(string $startDateIso, string $endDateIso): array
    {
        $start = self::parseIsoDate($startDateIso, 'Startdatum');
        $end = self::parseIsoDate($endDateIso, 'Enddatum');

        if ($end < $start) {
            throw new \InvalidArgumentException('Das Enddatum darf nicht vor dem Startdatum liegen.');
        }

        $years = [];
        $current = $start;
        while ($current <= $end) {
            $isoYear = IsoWeek::fromDate($current)->year;
            $years[$isoYear] = $isoYear;
            $current = $current->modify('+1 day');
        }

        return array_values($years);
    }

    /**
     * @param array<int, WorkspaceSnapshot> $snapshotsByYear
     *
     * @return array<int, array<int, array<int, string>>>
     */
    public static function extractFacilityDayNoticesByYearWeek(array $snapshotsByYear): array
    {
        $result = [];
        foreach ($snapshotsByYear as $year => $snapshot) {
            foreach ($snapshot->weeks as $week) {
                if ($week->facilityDayNotices !== []) {
                    $result[$year][$week->weekNumber] = $week->facilityDayNotices;
                }
            }
        }

        return $result;
    }

    public static function parseIsoDate(string $dateIso, string $label): \DateTimeImmutable
    {
        $trimmed = trim($dateIso);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed) !== 1) {
            throw new \InvalidArgumentException(sprintf('%s muss im Format JJJJ-MM-TT angegeben werden.', $label));
        }

        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $trimmed, new \DateTimeZone('UTC'));
        if ($parsed === false || $parsed->format('Y-m-d') !== $trimmed) {
            throw new \InvalidArgumentException(sprintf('%s ist kein gueltiges Kalenderdatum.', $label));
        }

        return $parsed;
    }
}
