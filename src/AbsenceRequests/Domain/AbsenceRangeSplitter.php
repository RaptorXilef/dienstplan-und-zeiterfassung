<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Domain;

/**
 * Pure domain service that splits an existing absence request's workdays around overlapping sick-leave dates.
 *
 * Contiguous non-sick workdays remain grouped across non-sick weekends/holidays; splits happen only where
 * at least one sick workday interrupts the request.
 */
final readonly class AbsenceRangeSplitter
{
    /**
     * @param list<WorkdaySlot>   $requestWorkdays
     * @param array<string, true> $sickDateSet
     */
    public function split(array $requestWorkdays, array $sickDateSet): AbsenceRangeSplitResult
    {
        if ($requestWorkdays === []) {
            return new AbsenceRangeSplitResult(
                overlappingDates: [],
                remainingSegments: [],
            );
        }

        $sorted = $requestWorkdays;
        usort(
            $sorted,
            static fn (WorkdaySlot $left, WorkdaySlot $right): int => $left->dateIso <=> $right->dateIso,
        );

        /** @var list<string> $overlappingDates */
        $overlappingDates = [];
        /** @var list<AbsenceRangeSegment> $remainingSegments */
        $remainingSegments = [];
        /** @var list<WorkdaySlot> $currentRun */
        $currentRun = [];

        foreach ($sorted as $slot) {
            if (isset($sickDateSet[$slot->dateIso])) {
                $overlappingDates[] = $slot->dateIso;
                if ($currentRun !== []) {
                    $remainingSegments[] = new AbsenceRangeSegment(
                        startDateIso: $currentRun[0]->dateIso,
                        endDateIso: $currentRun[count($currentRun) - 1]->dateIso,
                        workdays: $currentRun,
                    );
                    $currentRun = [];
                }

                continue;
            }

            $currentRun[] = $slot;
        }

        if ($currentRun !== []) {
            $remainingSegments[] = new AbsenceRangeSegment(
                startDateIso: $currentRun[0]->dateIso,
                endDateIso: $currentRun[count($currentRun) - 1]->dateIso,
                workdays: $currentRun,
            );
        }

        return new AbsenceRangeSplitResult(
            overlappingDates: $overlappingDates,
            remainingSegments: $remainingSegments,
        );
    }
}
