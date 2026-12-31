<?php

declare(strict_types=1);

namespace App\TimeTracking\Domain;

final readonly class TeamPresenceChartCalculator
{
    public const int DEFAULT_WINDOW_START_MINUTE = 360; // 06:00
    public const int DEFAULT_WINDOW_END_MINUTE = 1080; // 18:00
    public const int STEP_MINUTES = 15;
    public const string UNASSIGNED_KEY = 'unassigned';
    public const string UNASSIGNED_LABEL = 'Ohne Bereich';
    public const string HOUSE_KEY = 'house';
    public const string HOUSE_LABEL = 'Haus gesamt';

    /**
     * @param list<TeamPresenceStaffInput>          $staffInputs
     * @param list<TeamPresenceRecordInput>         $recordInputs
     * @param list<array{id: string, name: string}> $visibleAreas
     *
     * @return array{
     *     date: string,
     *     dateLabel: string,
     *     isToday: bool,
     *     currentMinuteOfDay: ?int,
     *     qualification: string,
     *     windowStartMinute: int,
     *     windowEndMinute: int,
     *     stepMinutes: int,
     *     isAreaRestricted: bool,
     *     house: ?TeamPresenceChartSeries,
     *     areas: list<TeamPresenceChartSeries>
     * }
     */
    public function calculate(
        string $dateIso,
        array $staffInputs,
        array $recordInputs,
        array $visibleAreas,
        TeamPresenceQualificationFilter $qualification,
        bool $isAreaRestricted,
        \DateTimeImmutable $now,
        string $timezoneName = OvernightShiftPolicy::DEFAULT_TIMEZONE,
    ): array {
        $tz = new \DateTimeZone($timezoneName);
        $dayStart = new \DateTimeImmutable($dateIso.' 00:00:00', $tz);
        $dayEnd = $dayStart->modify('+1 day');
        $dayStartTs = $dayStart->getTimestamp();
        $dayEndTs = $dayEnd->getTimestamp();

        $nowLocal = $now->setTimezone($tz);
        $todayIso = $nowLocal->format('Y-m-d');
        $isToday = $dateIso === $todayIso;
        $isFutureDate = $dateIso > $todayIso;
        $currentMinuteOfDay = $isToday
            ? ((int) $nowLocal->format('H')) * 60 + ((int) $nowLocal->format('i'))
            : null;

        $visibleAreaIds = [];
        foreach ($visibleAreas as $area) {
            $visibleAreaIds[$area['id']] = true;
        }

        /** @var list<TeamPresenceStaffInput> $matchingStaff */
        $matchingStaff = [];
        foreach ($staffInputs as $staff) {
            if (!$qualification->matches($staff->isSpecialist)) {
                continue;
            }
            if ($isAreaRestricted && ($staff->areaId === null || !isset($visibleAreaIds[$staff->areaId]))) {
                continue;
            }
            $matchingStaff[] = $staff;
        }

        /**
         * @var list<array{
         *     staffId: string,
         *     areaId: ?string,
         *     workRanges: list<array{0: int, 1: int, 2: bool}>,
         *     breakRanges: list<array{0: int, 1: int, 2: bool}>
         * }> $preparedRecords
         */
        $preparedRecords = [];
        $windowStartMinute = self::DEFAULT_WINDOW_START_MINUTE;
        $windowEndMinute = self::DEFAULT_WINDOW_END_MINUTE;

        foreach ($recordInputs as $record) {
            if (!$qualification->matches($record->isSpecialist)) {
                continue;
            }
            if ($isAreaRestricted && ($record->areaId === null || !isset($visibleAreaIds[$record->areaId]))) {
                continue;
            }

            $openCapTs = $record->openSegmentCapAt?->getTimestamp();
            $workRanges = $this->clipIntervals($record->workIntervals, $dayStartTs, $dayEndTs, $openCapTs);
            if ($workRanges === []) {
                continue;
            }
            $breakRanges = $this->clipIntervals($record->breakIntervals, $dayStartTs, $dayEndTs, $openCapTs);

            foreach ($workRanges as [$startTs, $endTs]) {
                $startMinute = $this->timestampToMinuteOfDay($startTs, $dayStart, $dayStartTs, $dayEndTs, $tz);
                $endMinute = $this->timestampToMinuteOfDay($endTs, $dayStart, $dayStartTs, $dayEndTs, $tz);

                if ($startMinute < $windowStartMinute) {
                    $windowStartMinute = max(0, (int) floor($startMinute / 60) * 60);
                }
                if ($endMinute > $windowEndMinute) {
                    $windowEndMinute = min(1440, (int) ceil($endMinute / 60) * 60);
                }
            }

            $preparedRecords[] = [
                'staffId' => $record->staffId,
                'areaId' => $record->areaId,
                'workRanges' => $workRanges,
                'breakRanges' => $breakRanges,
            ];
        }

        if ($windowEndMinute <= $windowStartMinute) {
            $windowEndMinute = min(1440, $windowStartMinute + 60);
        }

        /** @var list<array{minuteOfDay: int, label: string, timestamp: ?int}> $buckets */
        $buckets = [];
        for ($minute = $windowStartMinute; $minute <= $windowEndMinute; $minute += self::STEP_MINUTES) {
            $isFutureBucket = $isFutureDate || ($currentMinuteOfDay !== null && $minute > $currentMinuteOfDay);
            $bucketTs = $isFutureBucket ? null : $dayStart->modify(sprintf('+%d minutes', $minute))->getTimestamp();
            $buckets[] = [
                'minuteOfDay' => $minute,
                'label' => $this->formatMinuteLabel($minute),
                'timestamp' => $bucketTs,
            ];
        }

        $houseSeries = $isAreaRestricted
            ? null
            : $this->buildSeries(
                key: self::HOUSE_KEY,
                label: self::HOUSE_LABEL,
                staffInputs: $matchingStaff,
                preparedRecords: $preparedRecords,
                buckets: $buckets,
                areaIdFilter: null,
                matchAllAreas: true,
            );

        $areaSeries = [];
        foreach ($visibleAreas as $area) {
            $areaSeries[] = $this->buildSeries(
                key: $area['id'],
                label: $area['name'],
                staffInputs: $matchingStaff,
                preparedRecords: $preparedRecords,
                buckets: $buckets,
                areaIdFilter: $area['id'],
                matchAllAreas: false,
            );
        }

        if (!$isAreaRestricted) {
            $hasUnassigned = false;
            foreach ($matchingStaff as $staff) {
                if ($staff->areaId === null && ($staff->isEmployedOnDate || $staff->hasScheduledShiftOnDate)) {
                    $hasUnassigned = true;
                    break;
                }
            }
            if (!$hasUnassigned) {
                foreach ($preparedRecords as $rec) {
                    if ($rec['areaId'] === null) {
                        $hasUnassigned = true;
                        break;
                    }
                }
            }

            if ($hasUnassigned) {
                $areaSeries[] = $this->buildSeries(
                    key: self::UNASSIGNED_KEY,
                    label: self::UNASSIGNED_LABEL,
                    staffInputs: $matchingStaff,
                    preparedRecords: $preparedRecords,
                    buckets: $buckets,
                    areaIdFilter: null,
                    matchAllAreas: false,
                );
            }
        }

        return [
            'date' => $dateIso,
            'dateLabel' => $dayStart->format('d.m.Y'),
            'isToday' => $isToday,
            'currentMinuteOfDay' => $currentMinuteOfDay,
            'qualification' => $qualification->value,
            'windowStartMinute' => $windowStartMinute,
            'windowEndMinute' => $windowEndMinute,
            'stepMinutes' => self::STEP_MINUTES,
            'isAreaRestricted' => $isAreaRestricted,
            'house' => $houseSeries,
            'areas' => $areaSeries,
        ];
    }

    /**
     * @param list<TeamPresenceStaffInput> $staffInputs
     * @param list<array{
     *     staffId: string,
     *     areaId: ?string,
     *     workRanges: list<array{0: int, 1: int, 2: bool}>,
     *     breakRanges: list<array{0: int, 1: int, 2: bool}>
     * }> $preparedRecords
     * @param list<array{minuteOfDay: int, label: string, timestamp: ?int}> $buckets
     */
    private function buildSeries(
        string $key,
        string $label,
        array $staffInputs,
        array $preparedRecords,
        array $buckets,
        ?string $areaIdFilter,
        bool $matchAllAreas,
    ): TeamPresenceChartSeries {
        $employedStaff = [];
        $scheduledStaff = [];
        foreach ($staffInputs as $staff) {
            if (!$matchAllAreas && $staff->areaId !== $areaIdFilter) {
                continue;
            }
            if ($staff->isEmployedOnDate) {
                $employedStaff[$staff->staffId] = true;
                if ($staff->hasScheduledShiftOnDate) {
                    $scheduledStaff[$staff->staffId] = true;
                }
            }
        }

        $scopedRecords = [];
        foreach ($preparedRecords as $rec) {
            if (!$matchAllAreas && $rec['areaId'] !== $areaIdFilter) {
                continue;
            }
            $scopedRecords[] = $rec;
        }

        $points = [];
        $peakActual = 0;

        foreach ($buckets as $bucket) {
            $bucketTs = $bucket['timestamp'];
            if ($bucketTs === null) {
                $points[] = [
                    'minuteOfDay' => $bucket['minuteOfDay'],
                    'label' => $bucket['label'],
                    'actual' => null,
                ];
                continue;
            }

            $presentStaff = [];
            foreach ($scopedRecords as $rec) {
                if (isset($presentStaff[$rec['staffId']])) {
                    continue;
                }
                if (!$this->coversTimestamp($rec['workRanges'], $bucketTs)) {
                    continue;
                }
                if ($this->coversTimestamp($rec['breakRanges'], $bucketTs)) {
                    continue;
                }
                $presentStaff[$rec['staffId']] = true;
            }

            $count = count($presentStaff);
            if ($count > $peakActual) {
                $peakActual = $count;
            }

            $points[] = [
                'minuteOfDay' => $bucket['minuteOfDay'],
                'label' => $bucket['label'],
                'actual' => $count,
            ];
        }

        $employedCeiling = count($employedStaff);
        $scheduledTarget = count($scheduledStaff);

        return new TeamPresenceChartSeries(
            key: $key,
            label: $label,
            employedCeiling: $employedCeiling,
            scheduledTarget: $scheduledTarget,
            peakActual: $peakActual,
            yMax: max(1, $employedCeiling, $scheduledTarget, $peakActual),
            points: $points,
        );
    }

    /**
     * @param list<TimeInterval> $intervals
     *
     * @return list<array{0: int, 1: int, 2: bool}> tuples of [clippedStartTs, clippedEndTs, isOpenCapInclusive]
     */
    private function clipIntervals(
        array $intervals,
        int $dayStartTs,
        int $dayEndTs,
        ?int $openCapTs,
    ): array {
        $clipped = [];
        foreach ($intervals as $interval) {
            $startTs = $interval->startAt->getTimestamp();
            $isOpen = $interval->endAt === null;

            if ($isOpen) {
                if ($openCapTs === null || $openCapTs < $startTs) {
                    continue;
                }
                $endTs = $openCapTs;
            } else {
                $endTs = $interval->endAt->getTimestamp();
                if ($endTs <= $startTs) {
                    continue;
                }
            }

            $cStart = max($dayStartTs, $startTs);
            $cEnd = min($dayEndTs, $endTs);

            if ($isOpen) {
                if ($cEnd < $cStart) {
                    continue;
                }
                $inclusive = $endTs <= $dayEndTs;
                $clipped[] = [$cStart, $cEnd, $inclusive];
            } else {
                if ($cEnd <= $cStart) {
                    continue;
                }
                $clipped[] = [$cStart, $cEnd, false];
            }
        }

        return $clipped;
    }

    /**
     * @param list<array{0: int, 1: int, 2: bool}> $ranges
     */
    private function coversTimestamp(array $ranges, int $timestamp): bool
    {
        foreach ($ranges as [$startTs, $endTs, $inclusive]) {
            if ($inclusive) {
                if ($timestamp >= $startTs && $timestamp <= $endTs) {
                    return true;
                }
            } elseif ($timestamp >= $startTs && $timestamp < $endTs) {
                return true;
            }
        }

        return false;
    }

    private function timestampToMinuteOfDay(
        int $timestamp,
        \DateTimeImmutable $dayStart,
        int $dayStartTs,
        int $dayEndTs,
        \DateTimeZone $tz,
    ): int {
        if ($timestamp <= $dayStartTs) {
            return 0;
        }
        if ($timestamp >= $dayEndTs) {
            return 1440;
        }

        $local = (new \DateTimeImmutable('@'.$timestamp))->setTimezone($tz);
        if ($local->format('Y-m-d') !== $dayStart->format('Y-m-d')) {
            return 1440;
        }

        return ((int) $local->format('H')) * 60 + ((int) $local->format('i'));
    }

    private function formatMinuteLabel(int $minuteOfDay): string
    {
        if ($minuteOfDay >= 1440) {
            return '24:00';
        }

        return sprintf('%02d:%02d', intdiv($minuteOfDay, 60), $minuteOfDay % 60);
    }
}
