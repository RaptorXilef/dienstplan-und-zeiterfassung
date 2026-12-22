<?php

declare(strict_types=1);

namespace App\TimeTracking\Infrastructure\Persistence;

use App\Contracts\TimeTracking\DashboardPunchStatus;
use App\Contracts\TimeTracking\OpenPastTimeRecordSummary;
use App\Contracts\TimeTracking\TrackedDaySummary;
use App\Contracts\TimeTracking\TrackedWorkTimeProviderInterface;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\SharedKernel\Domain\FacilityId;
use App\TimeTracking\Application\Port\TimeRecordRepositoryInterface;
use App\TimeTracking\Domain\PunchSessionStatus;
use App\TimeTracking\Domain\TimeInterval;
use App\TimeTracking\Infrastructure\Persistence\Entity\TimeRecordEntity;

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

            /** @var list<ShiftBlockRecord> $allBlocks */
            $allBlocks = [];
            /** @var list<string> $blockWorkLocations */
            $blockWorkLocations = [];
            $hasRemoteWork = false;
            $remoteWorkMinutes = 0;
            foreach ($segments as $segment) {
                if ($segment->endAt === null) {
                    continue;
                }
                $allBlocks[] = new ShiftBlockRecord(
                    startHour: (int) $segment->startAt->format('H'),
                    startMinute: (int) $segment->startAt->format('i'),
                    endHour: (int) $segment->endAt->format('H'),
                    endMinute: (int) $segment->endAt->format('i'),
                );
                $blockWorkLocations[] = $segment->workLocation->value;
                if ($segment->workLocation->isRemote()) {
                    $hasRemoteWork = true;
                    $remoteWorkMinutes += $segment->durationMinutes();
                }
            }

            if ($allBlocks === []) {
                continue;
            }

            $firstBlock = $allBlocks[0];
            $secondBlock = $allBlocks[1] ?? null;

            /** @var list<ShiftBlockRecord> $breakBlocks */
            $breakBlocks = [];
            foreach ($record->getBreaks() as $breakInterval) {
                if ($breakInterval->endAt === null) {
                    continue;
                }
                $breakBlocks[] = new ShiftBlockRecord(
                    startHour: (int) $breakInterval->startAt->format('H'),
                    startMinute: (int) $breakInterval->startAt->format('i'),
                    endHour: (int) $breakInterval->endAt->format('H'),
                    endMinute: (int) $breakInterval->endAt->format('i'),
                );
            }

            $billedSummary = $this->formatIntervals($segments);
            $physicalSegments = $record->getPhysicalSegments();
            $physicalSummary = $this->formatIntervals($physicalSegments);
            $physicalPresenceLabel = ($physicalSummary !== '' && $physicalSummary !== $billedSummary)
                ? 'Anwesend: '.$physicalSummary
                : null;

            $summary = new TrackedDaySummary(
                date: $record->getWorkDateIso(),
                staffId: $record->getStaffId(),
                checkInHour: $firstBlock->startHour,
                checkInMinute: $firstBlock->startMinute,
                checkOutHour: $firstBlock->endHour,
                checkOutMinute: $firstBlock->endMinute,
                recordedBreakMinutes: $record->getRawStampedBreakMinutes() > 0 ? $record->getRawStampedBreakMinutes() : $record->getStampedBreakMinutes(),
                effectiveBreakMinutes: $record->getEffectiveBreakMinutes(),
                netMinutes: $record->getNetMinutes(),
                wasRetroactivelyEdited: $record->wasRetroactivelyEdited(),
                confirmationStatus: $record->getConfirmationStatus()->value,
                secondBlockStartHour: $secondBlock?->startHour,
                secondBlockStartMinute: $secondBlock?->startMinute,
                secondBlockEndHour: $secondBlock?->endHour,
                secondBlockEndMinute: $secondBlock?->endMinute,
                physicalPresenceLabel: $physicalPresenceLabel,
                spontaneousOvertimeReason: $record->getSpontaneousOvertimeReason(),
                statutoryBreakWarningTriggered: $record->isStatutoryBreakWarningTriggered(),
                appliedBreakGraceMinutes: $record->getAppliedBreakGraceMinutes(),
                allBlocks: $allBlocks,
                hasRemoteWork: $hasRemoteWork,
                remoteWorkMinutes: $remoteWorkMinutes,
                blockWorkLocations: $blockWorkLocations,
                breakBlocks: $breakBlocks,
            );

            $byStaffAndDate[$record->getStaffIdString()][$record->getWorkDateIso()] = $summary;
        }

        return $byStaffAndDate;
    }

    public function findOpenBeforeDateForFacility(FacilityId $facilityId, \DateTimeImmutable $beforeDate): array
    {
        $records = $this->timeRecordRepository->findOpenBeforeDateByFacility($facilityId, $beforeDate);

        /** @var array<string, array<string, OpenPastTimeRecordSummary>> $byStaffAndDate */
        $byStaffAndDate = [];

        foreach ($records as $record) {
            $summary = self::toOpenPastSummary($record);
            if ($summary === null) {
                continue;
            }
            $byStaffAndDate[$record->getStaffIdString()][$record->getWorkDateIso()] = $summary;
        }

        return $byStaffAndDate;
    }

    public static function toOpenPastSummary(TimeRecordEntity $record): ?OpenPastTimeRecordSummary
    {
        $segments = $record->getSegments();
        if ($segments === []) {
            return null;
        }

        $firstCheckInFormatted = $segments[0]->startAt->format('H:i');
        $openBlockStartFormatted = $firstCheckInFormatted;

        /** @var list<ShiftBlockRecord> $completedBlocks */
        $completedBlocks = [];
        /** @var list<string> $completedBlockWorkLocations */
        $completedBlockWorkLocations = [];

        foreach ($segments as $segment) {
            if ($segment->endAt === null) {
                $openBlockStartFormatted = $segment->startAt->format('H:i');
                continue;
            }

            $completedBlocks[] = new ShiftBlockRecord(
                startHour: (int) $segment->startAt->format('H'),
                startMinute: (int) $segment->startAt->format('i'),
                endHour: (int) $segment->endAt->format('H'),
                endMinute: (int) $segment->endAt->format('i'),
            );
            $completedBlockWorkLocations[] = $segment->workLocation->value;
        }

        /** @var list<ShiftBlockRecord> $breakBlocks */
        $breakBlocks = [];
        $breakSeconds = 0;
        foreach ($record->getBreaks() as $breakInterval) {
            if ($breakInterval->endAt === null) {
                continue;
            }
            $breakBlocks[] = new ShiftBlockRecord(
                startHour: (int) $breakInterval->startAt->format('H'),
                startMinute: (int) $breakInterval->startAt->format('i'),
                endHour: (int) $breakInterval->endAt->format('H'),
                endMinute: (int) $breakInterval->endAt->format('i'),
            );
            $breakSeconds += $breakInterval->durationSeconds();
        }

        $status = match ($record->getStatus()) {
            PunchSessionStatus::Working => DashboardPunchStatus::Working,
            PunchSessionStatus::OnBreak => DashboardPunchStatus::OnBreak,
            PunchSessionStatus::CheckedOut => DashboardPunchStatus::CheckedOut,
            default => DashboardPunchStatus::NotStarted,
        };

        return new OpenPastTimeRecordSummary(
            recordId: $record->getId(),
            staffId: $record->getStaffId(),
            workDateIso: $record->getWorkDateIso(),
            workDateLabel: $record->getWorkDate()->format('d.m.Y'),
            status: $status,
            firstCheckInFormatted: $firstCheckInFormatted,
            openBlockStartFormatted: $openBlockStartFormatted,
            completedBlocks: $completedBlocks,
            completedBlockWorkLocations: $completedBlockWorkLocations,
            breakBlocks: $breakBlocks,
            stampedBreakMinutes: max($record->getStampedBreakMinutes(), intdiv($breakSeconds, 60)),
        );
    }

    /**
     * Formats ALL intervals (including open intervals as HH:MM-offen) so multi-block physical presence is never truncated.
     *
     * @param list<TimeInterval> $intervals
     */
    private function formatIntervals(array $intervals): string
    {
        $parts = [];
        foreach ($intervals as $interval) {
            $endLabel = $interval->endAt !== null ? $interval->endAt->format('H:i') : 'offen';
            $parts[] = $interval->startAt->format('H:i').'-'.$endLabel;
        }

        return implode(', ', $parts);
    }
}
