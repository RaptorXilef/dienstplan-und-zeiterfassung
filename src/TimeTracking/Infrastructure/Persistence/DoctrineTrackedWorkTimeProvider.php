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
use App\TimeTracking\Domain\MidnightIntervalSplitter;
use App\TimeTracking\Domain\OvernightShiftPolicy;
use App\TimeTracking\Domain\PunchSessionStatus;
use App\TimeTracking\Domain\TimeInterval;
use App\TimeTracking\Infrastructure\Persistence\Entity\TimeRecordEntity;

final readonly class DoctrineTrackedWorkTimeProvider implements TrackedWorkTimeProviderInterface
{
    public function __construct(
        private TimeRecordRepositoryInterface $timeRecordRepository,
        private MidnightIntervalSplitter $midnightSplitter = new MidnightIntervalSplitter(),
        private OvernightShiftPolicy $overnightPolicy = new OvernightShiftPolicy(),
    ) {
    }

    public function findConfirmedOrActiveInDateRange(
        FacilityId $facilityId,
        \DateTimeImmutable $fromDate,
        \DateTimeImmutable $toDate,
    ): array {
        $records = $this->timeRecordRepository->findCheckedOutByFacilityInDateRange($facilityId, $fromDate, $toDate);
        $rangeStartIso = $fromDate->format('Y-m-d');
        $rangeEndIso = $toDate->format('Y-m-d');

        /** @var array<string, array<string, TrackedDaySummary>> $byStaffAndDate */
        $byStaffAndDate = [];

        foreach ($records as $record) {
            $segments = $record->getSegments();
            if ($segments === [] || $segments[0]->endAt === null) {
                continue;
            }

            $totalRecordedBreak = $record->getRawStampedBreakMinutes() > 0
                ? $record->getRawStampedBreakMinutes()
                : $record->getStampedBreakMinutes();

            $slices = $this->midnightSplitter->split(
                anchorWorkDateIso: $record->getWorkDateIso(),
                segments: $segments,
                breaks: $record->getBreaks(),
                totalRecordedBreakMinutes: $totalRecordedBreak,
                totalEffectiveBreakMinutes: $record->getEffectiveBreakMinutes(),
                totalAppliedBreakGraceMinutes: $record->getAppliedBreakGraceMinutes(),
                totalNetMinutes: $record->getNetMinutes(),
            );

            if ($slices === []) {
                continue;
            }

            $billedSummary = $this->formatIntervals($segments);
            $physicalSegments = $record->getPhysicalSegments();
            $physicalSummary = $this->formatIntervals($physicalSegments);
            $physicalPresenceLabel = ($physicalSummary !== '' && $physicalSummary !== $billedSummary)
                ? 'Anwesend: '.$physicalSummary
                : null;

            $staffIdStr = $record->getStaffIdString();
            foreach ($slices as $slice) {
                if ($slice->dateIso < $rangeStartIso || $slice->dateIso > $rangeEndIso) {
                    continue;
                }
                if ($slice->workBlocks === []) {
                    continue;
                }

                $firstBlock = $slice->workBlocks[0];
                $secondBlock = $slice->workBlocks[1] ?? null;

                $summary = new TrackedDaySummary(
                    date: $slice->dateIso,
                    staffId: $record->getStaffId(),
                    checkInHour: $firstBlock->startHour,
                    checkInMinute: $firstBlock->startMinute,
                    checkOutHour: $firstBlock->endHour,
                    checkOutMinute: $firstBlock->endMinute,
                    recordedBreakMinutes: $slice->recordedBreakMinutes,
                    effectiveBreakMinutes: $slice->effectiveBreakMinutes,
                    netMinutes: $slice->netMinutes,
                    wasRetroactivelyEdited: $record->wasRetroactivelyEdited(),
                    confirmationStatus: $record->getConfirmationStatus()->value,
                    secondBlockStartHour: $secondBlock?->startHour,
                    secondBlockStartMinute: $secondBlock?->startMinute,
                    secondBlockEndHour: $secondBlock?->endHour,
                    secondBlockEndMinute: $secondBlock?->endMinute,
                    physicalPresenceLabel: $physicalPresenceLabel,
                    spontaneousOvertimeReason: $record->getSpontaneousOvertimeReason(),
                    statutoryBreakWarningTriggered: $record->isStatutoryBreakWarningTriggered(),
                    appliedBreakGraceMinutes: $slice->appliedBreakGraceMinutes,
                    allBlocks: $slice->workBlocks,
                    hasRemoteWork: $slice->hasRemoteWork,
                    remoteWorkMinutes: $slice->remoteWorkMinutes,
                    blockWorkLocations: $slice->blockWorkLocations,
                    breakBlocks: $slice->breakBlocks,
                    continuesNextDay: $slice->continuesNextDay,
                    continuesFromPreviousDay: $slice->continuesFromPreviousDay,
                    overnightSourceDateIso: $slice->overnightSourceDateIso,
                    overnightTargetDateIso: $slice->overnightTargetDateIso,
                    grossMinutes: $slice->grossMinutes ?? ($slice->netMinutes + $slice->effectiveBreakMinutes),
                );

                if (isset($byStaffAndDate[$staffIdStr][$slice->dateIso])) {
                    $byStaffAndDate[$staffIdStr][$slice->dateIso] = $this->mergeDaySummaries(
                        $byStaffAndDate[$staffIdStr][$slice->dateIso],
                        $summary,
                    );
                } else {
                    $byStaffAndDate[$staffIdStr][$slice->dateIso] = $summary;
                }
            }
        }

        return $byStaffAndDate;
    }

    public function findOpenBeforeDateForFacility(
        FacilityId $facilityId,
        \DateTimeImmutable $beforeDate,
        ?\DateTimeImmutable $now = null,
    ): array {
        $records = $this->timeRecordRepository->findOpenBeforeDateByFacility($facilityId, $beforeDate);

        /** @var array<string, array<string, OpenPastTimeRecordSummary>> $byStaffAndDate */
        $byStaffAndDate = [];

        foreach ($records as $record) {
            if (
                $now !== null
                && $this->overnightPolicy->isActiveOvernightFromIntervals(
                    status: $record->getStatus(),
                    workDate: $record->getWorkDate(),
                    physicalSegments: $record->getPhysicalSegments(),
                    billedSegments: $record->getSegments(),
                    now: $now,
                )
            ) {
                continue;
            }

            $summary = self::toOpenPastSummary($record);
            if ($summary === null) {
                continue;
            }
            $byStaffAndDate[$record->getStaffIdString()][$record->getWorkDateIso()] = $summary;
        }

        return $byStaffAndDate;
    }

    private function mergeDaySummaries(TrackedDaySummary $existing, TrackedDaySummary $incoming): TrackedDaySummary
    {
        $existingBlocks = $existing->allEffectiveBlocks();
        $incomingBlocks = $incoming->allEffectiveBlocks();

        /** @var list<array{block: ShiftBlockRecord, location: string}> $paired */
        $paired = [];
        foreach ($existingBlocks as $idx => $block) {
            $paired[] = [
                'block' => $block,
                'location' => $existing->blockWorkLocations[$idx] ?? 'on_site',
            ];
        }
        foreach ($incomingBlocks as $idx => $block) {
            $paired[] = [
                'block' => $block,
                'location' => $incoming->blockWorkLocations[$idx] ?? 'on_site',
            ];
        }

        usort(
            $paired,
            static fn (array $a, array $b): int => [
                ($a['block']->startHour * 60) + $a['block']->startMinute,
                ($a['block']->endHour * 60) + $a['block']->endMinute,
            ] <=> [
                ($b['block']->startHour * 60) + $b['block']->startMinute,
                ($b['block']->endHour * 60) + $b['block']->endMinute,
            ],
        );

        $mergedBlocks = [];
        $mergedLocations = [];
        foreach ($paired as $pair) {
            $mergedBlocks[] = $pair['block'];
            $mergedLocations[] = $pair['location'];
        }

        $mergedBreaks = array_merge($existing->breakBlocks, $incoming->breakBlocks);
        usort(
            $mergedBreaks,
            static fn (ShiftBlockRecord $a, ShiftBlockRecord $b): int => (($a->startHour * 60) + $a->startMinute) <=> (($b->startHour * 60) + $b->startMinute),
        );

        $firstBlock = $mergedBlocks[0];
        $secondBlock = $mergedBlocks[1] ?? null;

        $presenceParts = array_values(array_filter(
            [$existing->physicalPresenceLabel, $incoming->physicalPresenceLabel],
            static fn (?string $label): bool => $label !== null && $label !== '',
        ));
        $mergedPresence = $presenceParts !== [] ? implode(' | ', array_unique($presenceParts)) : null;

        $reasonParts = array_values(array_filter(
            [$existing->spontaneousOvertimeReason, $incoming->spontaneousOvertimeReason],
            static fn (?string $reason): bool => $reason !== null && $reason !== '',
        ));
        $mergedReason = $reasonParts !== [] ? implode(' | ', array_unique($reasonParts)) : null;

        return new TrackedDaySummary(
            date: $existing->date,
            staffId: $existing->staffId,
            checkInHour: $firstBlock->startHour,
            checkInMinute: $firstBlock->startMinute,
            checkOutHour: $firstBlock->endHour,
            checkOutMinute: $firstBlock->endMinute,
            recordedBreakMinutes: $existing->recordedBreakMinutes + $incoming->recordedBreakMinutes,
            effectiveBreakMinutes: $existing->effectiveBreakMinutes + $incoming->effectiveBreakMinutes,
            netMinutes: $existing->netMinutes + $incoming->netMinutes,
            wasRetroactivelyEdited: $existing->wasRetroactivelyEdited || $incoming->wasRetroactivelyEdited,
            confirmationStatus: $incoming->confirmationStatus,
            secondBlockStartHour: $secondBlock?->startHour,
            secondBlockStartMinute: $secondBlock?->startMinute,
            secondBlockEndHour: $secondBlock?->endHour,
            secondBlockEndMinute: $secondBlock?->endMinute,
            physicalPresenceLabel: $mergedPresence,
            spontaneousOvertimeReason: $mergedReason,
            statutoryBreakWarningTriggered: $existing->statutoryBreakWarningTriggered || $incoming->statutoryBreakWarningTriggered,
            appliedBreakGraceMinutes: $existing->appliedBreakGraceMinutes + $incoming->appliedBreakGraceMinutes,
            allBlocks: $mergedBlocks,
            hasRemoteWork: $existing->hasRemoteWork || $incoming->hasRemoteWork,
            remoteWorkMinutes: $existing->remoteWorkMinutes + $incoming->remoteWorkMinutes,
            blockWorkLocations: $mergedLocations,
            breakBlocks: $mergedBreaks,
            continuesNextDay: $existing->continuesNextDay || $incoming->continuesNextDay,
            continuesFromPreviousDay: $existing->continuesFromPreviousDay || $incoming->continuesFromPreviousDay,
            overnightSourceDateIso: $existing->overnightSourceDateIso ?? $incoming->overnightSourceDateIso,
            overnightTargetDateIso: $existing->overnightTargetDateIso ?? $incoming->overnightTargetDateIso,
            grossMinutes: $existing->resolvedGrossMinutes() + $incoming->resolvedGrossMinutes(),
        );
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
