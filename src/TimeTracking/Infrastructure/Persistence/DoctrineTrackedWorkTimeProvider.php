<?php

declare(strict_types=1);

namespace App\TimeTracking\Infrastructure\Persistence;

use App\Contracts\TimeTracking\TrackedDaySummary;
use App\Contracts\TimeTracking\TrackedWorkTimeProviderInterface;
use App\SharedKernel\Domain\FacilityId;
use App\TimeTracking\Application\Port\TimeRecordRepositoryInterface;

final readonly class DoctrineTrackedWorkTimeProvider implements TrackedWorkTimeProviderInterface
{
    public function __construct(
        private TimeRecordRepositoryInterface $timeRecordRepository,
    ) {
    }

    public function findConfirmedOrActiveForYear(FacilityId $facilityId, int $year): array
    {
        $records = $this->timeRecordRepository->findCheckedOutByFacilityForYear($facilityId, $year);

        /** @var array<string, array<string, TrackedDaySummary>> $byStaffAndDate */
        $byStaffAndDate = [];

        foreach ($records as $record) {
            $segments = $record->getSegments();
            if ($segments === [] || $segments[0]->endAt === null) {
                continue;
            }

            $first = $segments[0];
            $second = isset($segments[1]) && $segments[1]->endAt !== null ? $segments[1] : null;
            $last = $segments[count($segments) - 1];

            $checkOutEnd = $second !== null ? $first->endAt : ($last->endAt ?? $first->endAt);

            $billedSummary = $this->formatIntervals($segments);
            $physicalSegments = $record->getPhysicalSegments();
            $physicalSummary = $this->formatIntervals($physicalSegments);
            $physicalPresenceLabel = ($physicalSummary !== '' && $physicalSummary !== $billedSummary)
                ? 'Anwesend: '.$physicalSummary
                : null;

            $summary = new TrackedDaySummary(
                date: $record->getWorkDateIso(),
                staffId: $record->getStaffId(),
                checkInHour: (int) $first->startAt->format('H'),
                checkInMinute: (int) $first->startAt->format('i'),
                checkOutHour: (int) $checkOutEnd->format('H'),
                checkOutMinute: (int) $checkOutEnd->format('i'),
                recordedBreakMinutes: $record->getRawStampedBreakMinutes() > 0 ? $record->getRawStampedBreakMinutes() : $record->getStampedBreakMinutes(),
                effectiveBreakMinutes: $record->getEffectiveBreakMinutes(),
                netMinutes: $record->getNetMinutes(),
                wasRetroactivelyEdited: $record->wasRetroactivelyEdited(),
                confirmationStatus: $record->getConfirmationStatus()->value,
                secondBlockStartHour: $second !== null ? (int) $second->startAt->format('H') : null,
                secondBlockStartMinute: $second !== null ? (int) $second->startAt->format('i') : null,
                secondBlockEndHour: $second !== null && $second->endAt !== null ? (int) $second->endAt->format('H') : null,
                secondBlockEndMinute: $second !== null && $second->endAt !== null ? (int) $second->endAt->format('i') : null,
                physicalPresenceLabel: $physicalPresenceLabel,
                spontaneousOvertimeReason: $record->getSpontaneousOvertimeReason(),
                statutoryBreakWarningTriggered: $record->isStatutoryBreakWarningTriggered(),
                appliedBreakGraceMinutes: $record->getAppliedBreakGraceMinutes(),
            );

            $byStaffAndDate[$record->getStaffIdString()][$record->getWorkDateIso()] = $summary;
        }

        return $byStaffAndDate;
    }

    /**
     * @param list<\App\TimeTracking\Domain\TimeInterval> $intervals
     */
    private function formatIntervals(array $intervals): string
    {
        $parts = [];
        foreach ($intervals as $interval) {
            if ($interval->endAt === null) {
                continue;
            }
            $parts[] = $interval->startAt->format('H:i').'-'.$interval->endAt->format('H:i');
        }

        return implode(', ', $parts);
    }
}
