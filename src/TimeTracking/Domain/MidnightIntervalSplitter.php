<?php

declare(strict_types=1);

namespace App\TimeTracking\Domain;

use App\Contracts\Workspace\ShiftBlockRecord;
use App\SharedKernel\Domain\WorkLocation;

final readonly class MidnightIntervalSplitter
{
    /**
     * Splits closed work segments and breaks at exact Europe/Berlin local midnight (24:00 / 00:00)
     * while preserving exact continuous-shift totals (zero phantom minutes lost or gained).
     *
     * @param list<TimeInterval> $segments
     * @param list<TimeInterval> $breaks
     *
     * @return list<MidnightSplitDaySlice>
     */
    public function split(
        string $anchorWorkDateIso,
        array $segments,
        array $breaks,
        int $totalRecordedBreakMinutes,
        int $totalEffectiveBreakMinutes,
        int $totalAppliedBreakGraceMinutes,
        int $totalNetMinutes,
    ): array {
        /**
         * @var array<string, array{
         *     workBlocks: list<ShiftBlockRecord>,
         *     blockWorkLocations: list<string>,
         *     breakBlocks: list<ShiftBlockRecord>,
         *     workSeconds: int,
         *     remoteSeconds: int,
         *     breakSeconds: int,
         *     hasRemoteWork: bool,
         *     continuesNextDay: bool,
         *     continuesFromPreviousDay: bool
         * }> $buckets
         */
        $buckets = [];
        $totalWorkSeconds = 0;

        foreach ($segments as $segment) {
            if ($segment->isOpen() || $segment->endAt === null) {
                continue;
            }

            $tz = $segment->startAt->getTimezone();
            $start = $segment->startAt;
            $end = $segment->endAt->setTimezone($tz);
            if ($end <= $start) {
                continue;
            }

            $totalWorkSeconds += max(0, $end->getTimestamp() - $start->getTimestamp());
            $cursor = $start;
            while ($cursor < $end) {
                $dateIso = $cursor->format('Y-m-d');
                $nextMidnight = $cursor->setTime(0, 0, 0)->modify('+1 day');
                $sliceEnd = $end < $nextMidnight ? $end : $nextMidnight;
                $sliceSeconds = max(0, $sliceEnd->getTimestamp() - $cursor->getTimestamp());
                $endsAtMidnight = $sliceEnd->getTimestamp() === $nextMidnight->getTimestamp();

                $block = new ShiftBlockRecord(
                    startHour: (int) $cursor->format('H'),
                    startMinute: (int) $cursor->format('i'),
                    endHour: $endsAtMidnight ? 24 : (int) $sliceEnd->format('H'),
                    endMinute: $endsAtMidnight ? 0 : (int) $sliceEnd->format('i'),
                );

                $buckets[$dateIso] ??= $this->emptyBucket();
                $buckets[$dateIso]['workBlocks'][] = $block;
                $buckets[$dateIso]['blockWorkLocations'][] = $segment->workLocation->value;
                $buckets[$dateIso]['workSeconds'] += $sliceSeconds;
                if ($segment->workLocation === WorkLocation::Remote) {
                    $buckets[$dateIso]['hasRemoteWork'] = true;
                    $buckets[$dateIso]['remoteSeconds'] += $sliceSeconds;
                }
                if ($end->getTimestamp() > $nextMidnight->getTimestamp()) {
                    $buckets[$dateIso]['continuesNextDay'] = true;
                }
                if ($cursor->getTimestamp() > $start->getTimestamp()) {
                    $buckets[$dateIso]['continuesFromPreviousDay'] = true;
                }

                $cursor = $sliceEnd;
            }
        }

        if ($buckets === []) {
            return [];
        }

        $totalBreakSeconds = 0;
        foreach ($breaks as $breakInterval) {
            if ($breakInterval->isOpen() || $breakInterval->endAt === null) {
                continue;
            }

            $tz = $breakInterval->startAt->getTimezone();
            $start = $breakInterval->startAt;
            $end = $breakInterval->endAt->setTimezone($tz);
            if ($end <= $start) {
                continue;
            }

            $totalBreakSeconds += max(0, $end->getTimestamp() - $start->getTimestamp());
            $cursor = $start;
            while ($cursor < $end) {
                $dateIso = $cursor->format('Y-m-d');
                $nextMidnight = $cursor->setTime(0, 0, 0)->modify('+1 day');
                $sliceEnd = $end < $nextMidnight ? $end : $nextMidnight;
                $sliceSeconds = max(0, $sliceEnd->getTimestamp() - $cursor->getTimestamp());
                $endsAtMidnight = $sliceEnd->getTimestamp() === $nextMidnight->getTimestamp();

                $breakBlock = new ShiftBlockRecord(
                    startHour: (int) $cursor->format('H'),
                    startMinute: (int) $cursor->format('i'),
                    endHour: $endsAtMidnight ? 24 : (int) $sliceEnd->format('H'),
                    endMinute: $endsAtMidnight ? 0 : (int) $sliceEnd->format('i'),
                );

                $targetDateIso = isset($buckets[$dateIso]) ? $dateIso : $anchorWorkDateIso;
                if (isset($buckets[$targetDateIso])) {
                    $buckets[$targetDateIso]['breakBlocks'][] = $breakBlock;
                    $buckets[$targetDateIso]['breakSeconds'] += $sliceSeconds;
                }

                $cursor = $sliceEnd;
            }
        }

        ksort($buckets);
        $dates = array_keys($buckets);
        $dateCount = count($dates);

        $computedTotalGross = intdiv($totalWorkSeconds, 60);
        $totalGrossMinutes = max($computedTotalGross, $totalNetMinutes + $totalEffectiveBreakMinutes);

        if ($dateCount === 1) {
            $singleDate = $dates[0];
            $bucket = $buckets[$singleDate];
            $remoteMinutes = min($totalGrossMinutes, intdiv($bucket['remoteSeconds'], 60));

            return [
                new MidnightSplitDaySlice(
                    dateIso: $singleDate,
                    workBlocks: $bucket['workBlocks'],
                    blockWorkLocations: $bucket['blockWorkLocations'],
                    breakBlocks: $bucket['breakBlocks'],
                    recordedBreakMinutes: $totalRecordedBreakMinutes,
                    effectiveBreakMinutes: $totalEffectiveBreakMinutes,
                    appliedBreakGraceMinutes: $totalAppliedBreakGraceMinutes,
                    netMinutes: $totalNetMinutes,
                    hasRemoteWork: $bucket['hasRemoteWork'],
                    remoteWorkMinutes: $remoteMinutes,
                    continuesNextDay: false,
                    continuesFromPreviousDay: false,
                    overnightSourceDateIso: null,
                    overnightTargetDateIso: null,
                    grossMinutes: $totalNetMinutes + $totalEffectiveBreakMinutes,
                ),
            ];
        }

        // Allocate gross minutes with zero phantom minutes across dates.
        /** @var array<string, int> $grossByDate */
        $grossByDate = [];
        $allocatedGross = 0;
        for ($i = 0; $i < $dateCount; ++$i) {
            $d = $dates[$i];
            if ($i < $dateCount - 1) {
                $mins = intdiv($buckets[$d]['workSeconds'], 60);
                $grossByDate[$d] = $mins;
                $allocatedGross += $mins;
            } else {
                $grossByDate[$d] = max(0, $totalGrossMinutes - $allocatedGross);
            }
        }

        // Allocate recorded break minutes across dates.
        /** @var array<string, int> $recBreakByDate */
        $recBreakByDate = [];
        $allocatedRecBreak = 0;
        if ($totalBreakSeconds > 0) {
            for ($i = 0; $i < $dateCount; ++$i) {
                $d = $dates[$i];
                if ($i < $dateCount - 1) {
                    $mins = min($grossByDate[$d], intdiv($buckets[$d]['breakSeconds'], 60));
                    $recBreakByDate[$d] = $mins;
                    $allocatedRecBreak += $mins;
                } else {
                    $recBreakByDate[$d] = max(0, $totalRecordedBreakMinutes - $allocatedRecBreak);
                }
            }
        } elseif ($totalRecordedBreakMinutes > 0 && $totalGrossMinutes > 0) {
            // Retroactive edit / time correction without explicit break intervals: proportional split.
            for ($i = 0; $i < $dateCount; ++$i) {
                $d = $dates[$i];
                if ($i < $dateCount - 1) {
                    $share = (int) floor(($totalRecordedBreakMinutes * $grossByDate[$d]) / $totalGrossMinutes);
                    $share = min($grossByDate[$d], max(0, $share));
                    $recBreakByDate[$d] = $share;
                    $allocatedRecBreak += $share;
                } else {
                    $recBreakByDate[$d] = max(0, $totalRecordedBreakMinutes - $allocatedRecBreak);
                }
            }
        } else {
            foreach ($dates as $d) {
                $recBreakByDate[$d] = 0;
            }
        }

        // Allocate grace minutes and effective break minutes so sum(effBreak) === totalEffectiveBreakMinutes.
        /** @var array<string, int> $graceByDate */
        $graceByDate = [];
        /** @var array<string, int> $effBreakByDate */
        $effBreakByDate = [];
        $remainingGrace = max(0, $totalAppliedBreakGraceMinutes);
        foreach ($dates as $d) {
            $takeGrace = min($recBreakByDate[$d], $remainingGrace);
            $graceByDate[$d] = $takeGrace;
            $remainingGrace -= $takeGrace;
            $effBreakByDate[$d] = min($grossByDate[$d], max(0, $recBreakByDate[$d] - $takeGrace));
        }

        // Reconcile any remaining effective break delta so sum(effBreakByDate) === totalEffectiveBreakMinutes.
        $effDelta = $totalEffectiveBreakMinutes - array_sum($effBreakByDate);
        if ($effDelta > 0) {
            for ($i = $dateCount - 1; $i >= 0 && $effDelta > 0; --$i) {
                $d = $dates[$i];
                $headroom = max(0, $grossByDate[$d] - $effBreakByDate[$d]);
                $add = min($headroom, $effDelta);
                $effBreakByDate[$d] += $add;
                $effDelta -= $add;
            }
        } elseif ($effDelta < 0) {
            $toRemove = -$effDelta;
            for ($i = $dateCount - 1; $i >= 0 && $toRemove > 0; --$i) {
                $d = $dates[$i];
                $sub = min($effBreakByDate[$d], $toRemove);
                $effBreakByDate[$d] -= $sub;
                $toRemove -= $sub;
            }
        }

        /** @var array<string, int> $netByDate */
        $netByDate = [];
        foreach ($dates as $d) {
            $netByDate[$d] = max(0, $grossByDate[$d] - $effBreakByDate[$d]);
        }

        // Reconcile any net rounding edge case onto the last slice so total net matches exact continuous net.
        $netDelta = $totalNetMinutes - array_sum($netByDate);
        if ($netDelta !== 0) {
            $lastDate = $dates[$dateCount - 1];
            $netByDate[$lastDate] = max(0, $netByDate[$lastDate] + $netDelta);
        }

        $slices = [];
        for ($i = 0; $i < $dateCount; ++$i) {
            $d = $dates[$i];
            $bucket = $buckets[$d];
            $remoteMinutes = min($grossByDate[$d], intdiv($bucket['remoteSeconds'], 60));

            $slices[] = new MidnightSplitDaySlice(
                dateIso: $d,
                workBlocks: $bucket['workBlocks'],
                blockWorkLocations: $bucket['blockWorkLocations'],
                breakBlocks: $bucket['breakBlocks'],
                recordedBreakMinutes: $recBreakByDate[$d],
                effectiveBreakMinutes: $effBreakByDate[$d],
                appliedBreakGraceMinutes: $graceByDate[$d],
                netMinutes: $netByDate[$d],
                hasRemoteWork: $bucket['hasRemoteWork'],
                remoteWorkMinutes: $remoteMinutes,
                continuesNextDay: $bucket['continuesNextDay'] || $i < $dateCount - 1,
                continuesFromPreviousDay: $bucket['continuesFromPreviousDay'] || $i > 0,
                overnightSourceDateIso: $i > 0 ? $dates[$i - 1] : null,
                overnightTargetDateIso: $i < $dateCount - 1 ? $dates[$i + 1] : null,
                grossMinutes: $netByDate[$d] + $effBreakByDate[$d],
            );
        }

        return $slices;
    }

    /**
     * @return array{
     *     workBlocks: list<ShiftBlockRecord>,
     *     blockWorkLocations: list<string>,
     *     breakBlocks: list<ShiftBlockRecord>,
     *     workSeconds: int,
     *     remoteSeconds: int,
     *     breakSeconds: int,
     *     hasRemoteWork: bool,
     *     continuesNextDay: bool,
     *     continuesFromPreviousDay: bool
     * }
     */
    private function emptyBucket(): array
    {
        return [
            'workBlocks' => [],
            'blockWorkLocations' => [],
            'breakBlocks' => [],
            'workSeconds' => 0,
            'remoteSeconds' => 0,
            'breakSeconds' => 0,
            'hasRemoteWork' => false,
            'continuesNextDay' => false,
            'continuesFromPreviousDay' => false,
        ];
    }
}
