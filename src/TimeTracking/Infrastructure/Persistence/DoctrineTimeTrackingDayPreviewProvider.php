<?php

declare(strict_types=1);

namespace App\TimeTracking\Infrastructure\Persistence;

use App\Contracts\TimeTracking\PlannedShiftLookupInterface;
use App\Contracts\TimeTracking\TimeTrackingDayPreview;
use App\Contracts\TimeTracking\TimeTrackingDayPreviewProviderInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\TimeTracking\Application\Port\TimeRecordRepositoryInterface;
use App\TimeTracking\Domain\PunchSessionStatus;

final readonly class DoctrineTimeTrackingDayPreviewProvider implements TimeTrackingDayPreviewProviderInterface
{
    public function __construct(
        private TimeRecordRepositoryInterface $timeRecordRepository,
        private PlannedShiftLookupInterface $plannedShiftLookup,
    ) {
    }

    public function getOwnDayPreview(
        FacilityId $facilityId,
        StaffId $staffId,
        string $dateIso,
    ): TimeTrackingDayPreview {
        $trimmedDate = trim($dateIso);
        $workDate = \DateTimeImmutable::createFromFormat('!Y-m-d', $trimmedDate, new \DateTimeZone('UTC'));
        if ($workDate === false || $workDate->format('Y-m-d') !== $trimmedDate) {
            throw new \InvalidArgumentException('Ungueltiges Datum (erwartet JJJJ-MM-TT).');
        }

        $dateGerman = $workDate->format('d.m.Y');
        $record = $this->timeRecordRepository->findByFacilityStaffAndDate($facilityId, $staffId, $workDate);
        $previousRecord = $this->timeRecordRepository->findByFacilityStaffAndDate(
            $facilityId,
            $staffId,
            $workDate->modify('-1 day'),
        );
        $plannedShift = $this->plannedShiftLookup->findForEmployeeOnDate($facilityId, $staffId, $trimmedDate);
        $plannedShiftSummary = $plannedShift?->formatSummary();
        if ($plannedShiftSummary === null && $record !== null) {
            $storedPlanned = $record->getPlannedShiftSummary();
            $plannedShiftSummary = ($storedPlanned !== null && trim($storedPlanned) !== '') ? trim($storedPlanned) : null;
        }

        $workBlocks = [];
        $breakIntervals = [];
        $hasOpenSegment = false;
        $openSince = null;
        $hasSpilloverFromPreviousDay = false;
        $suggestedEndsNextDay = false;

        // Include overnight spillover from previous day (00:00 - endAt on $trimmedDate)
        if ($previousRecord !== null && $previousRecord->getStatus() === PunchSessionStatus::CheckedOut) {
            foreach ($previousRecord->getSegments() as $prevSegment) {
                if ($prevSegment->endAt === null) {
                    continue;
                }
                $prevEndLocal = $prevSegment->endAt->setTimezone($prevSegment->startAt->getTimezone());
                if ($prevEndLocal->format('Y-m-d') !== $trimmedDate || $prevEndLocal->format('H:i') === '00:00') {
                    continue;
                }
                $hasSpilloverFromPreviousDay = true;
                $workBlocks[] = [
                    'start' => '00:00',
                    'end' => $prevEndLocal->format('H:i'),
                    'workLocation' => $prevSegment->workLocation->value,
                    'isRemote' => $prevSegment->workLocation->isRemote(),
                    'isOpen' => false,
                    'endsNextDay' => false,
                    'fromPreviousDay' => true,
                ];
            }

            if ($hasSpilloverFromPreviousDay) {
                foreach ($previousRecord->getBreaks() as $prevBreak) {
                    if ($prevBreak->endAt === null) {
                        continue;
                    }
                    $bStartLocal = $prevBreak->startAt;
                    $bEndLocal = $prevBreak->endAt->setTimezone($prevBreak->startAt->getTimezone());
                    if ($bEndLocal->format('Y-m-d') !== $trimmedDate || $bEndLocal->format('H:i') === '00:00') {
                        continue;
                    }
                    $effectiveStart = $bStartLocal->format('Y-m-d') === $trimmedDate
                        ? $bStartLocal
                        : $bEndLocal->setTime(0, 0, 0);
                    $breakIntervals[] = [
                        'start' => $effectiveStart->format('H:i'),
                        'end' => $bEndLocal->format('H:i'),
                        'durationMinutes' => max(0, intdiv($bEndLocal->getTimestamp() - $effectiveStart->getTimestamp(), 60)),
                        'isOpen' => false,
                        'endsNextDay' => false,
                        'fromPreviousDay' => true,
                    ];
                }
            }
        }

        if ($record !== null) {
            foreach ($record->getSegments() as $segment) {
                $startLocal = $segment->startAt;
                $endLocal = $segment->endAt?->setTimezone($segment->startAt->getTimezone());
                $startFormatted = $startLocal->format('H:i');
                $endFormatted = $endLocal?->format('H:i');
                $endsNextDay = $endLocal !== null && $endLocal->format('Y-m-d') > $trimmedDate;
                $isOpen = $segment->isOpen();
                if ($isOpen) {
                    $hasOpenSegment = true;
                    $openSince ??= $startFormatted;
                }
                if ($endsNextDay) {
                    $suggestedEndsNextDay = true;
                }

                $workBlocks[] = [
                    'start' => $startFormatted,
                    'end' => $endFormatted,
                    'workLocation' => $segment->workLocation->value,
                    'isRemote' => $segment->workLocation->isRemote(),
                    'isOpen' => $isOpen,
                    'endsNextDay' => $endsNextDay,
                    'fromPreviousDay' => false,
                ];
            }

            foreach ($record->getBreaks() as $breakInterval) {
                $bStartLocal = $breakInterval->startAt;
                $bEndLocal = $breakInterval->endAt?->setTimezone($breakInterval->startAt->getTimezone());
                $bEndsNextDay = $bEndLocal !== null && $bEndLocal->format('Y-m-d') > $trimmedDate;
                $breakIntervals[] = [
                    'start' => $bStartLocal->format('H:i'),
                    'end' => $bEndLocal?->format('H:i'),
                    'durationMinutes' => $breakInterval->durationMinutes(),
                    'isOpen' => $breakInterval->isOpen(),
                    'endsNextDay' => $bEndsNextDay,
                    'fromPreviousDay' => false,
                ];
            }
        }

        if (($record === null || ($record->getStatus() === PunchSessionStatus::NotStarted && !$hasSpilloverFromPreviousDay)) && $workBlocks === []) {
            $suggestedStart = $plannedShift?->formatBlock1Start();
            $suggestedEnd = $plannedShift?->formatFinalEnd();
            $suggestedBreakMinutes = ($plannedShift !== null && $plannedShift->plannedDurationMinutes() > 360) ? 30 : 0;

            return new TimeTrackingDayPreview(
                dateIso: $trimmedDate,
                dateGerman: $dateGerman,
                status: TimeTrackingDayPreview::STATUS_NO_RECORD,
                statusLabel: 'Keine Stempelung erfasst',
                openSince: null,
                workBlocks: [],
                breakIntervals: [],
                rawStampedBreakMinutes: 0,
                effectiveBreakMinutes: 0,
                netMinutes: null,
                netFormatted: null,
                plannedShiftSummary: $plannedShiftSummary,
                hasStampedData: false,
                suggestedStart: $suggestedStart,
                suggestedEnd: $suggestedEnd,
                suggestedBreakMinutes: $suggestedBreakMinutes,
                summaryText: sprintf('Am %s ist keine Stempelung erfasst.', $dateGerman),
                suggestedEndsNextDay: false,
            );
        }

        $isOpenStatus = $record !== null && (
            $hasOpenSegment
            || $record->getStatus() === PunchSessionStatus::Working
            || $record->getStatus() === PunchSessionStatus::OnBreak
        );

        if ($isOpenStatus && $openSince === null && $workBlocks !== []) {
            $openSince = $workBlocks[count($workBlocks) - 1]['start'];
        }

        $sumBreakMinutes = 0;
        foreach ($breakIntervals as $b) {
            $sumBreakMinutes += $b['durationMinutes'];
        }

        $rawStampedBreakMinutes = $record !== null
            ? ($record->getRawStampedBreakMinutes() > 0
                ? $record->getRawStampedBreakMinutes()
                : ($sumBreakMinutes > 0 ? $sumBreakMinutes : $record->getStampedBreakMinutes()))
            : $sumBreakMinutes;
        $effectiveBreakMinutes = $record?->getEffectiveBreakMinutes() ?? $sumBreakMinutes;

        $netMinutes = ($isOpenStatus || $record === null) ? null : $record->getNetMinutes();
        $netFormatted = $netMinutes !== null
            ? sprintf('%02d:%02d h', intdiv($netMinutes, 60), $netMinutes % 60)
            : null;

        $ownBlocks = array_values(array_filter(
            $workBlocks,
            static fn (array $block): bool => !$block['fromPreviousDay'],
        ));
        $suggestionBlocks = $ownBlocks !== [] ? $ownBlocks : $workBlocks;
        $suggestedStart = $suggestionBlocks !== [] ? $suggestionBlocks[0]['start'] : $plannedShift?->formatBlock1Start();
        $suggestedEnd = null;
        for ($i = count($suggestionBlocks) - 1; $i >= 0; --$i) {
            if ($suggestionBlocks[$i]['end'] !== null) {
                $suggestedEnd = $suggestionBlocks[$i]['end'];
                $suggestedEndsNextDay = $suggestionBlocks[$i]['endsNextDay'];
                break;
            }
        }
        $suggestedEnd ??= $plannedShift?->formatFinalEnd();
        $suggestedBreakMinutes = $rawStampedBreakMinutes > 0 ? $rawStampedBreakMinutes : $effectiveBreakMinutes;

        $blockParts = [];
        foreach ($workBlocks as $block) {
            $endPart = $block['end'] ?? 'offen';
            if ($block['endsNextDay']) {
                $endPart .= ' (+1)';
            }
            $label = sprintf('%s-%s', $block['start'], $endPart);
            if ($block['fromPreviousDay']) {
                $label .= ' (Vortag)';
            }
            if ($block['isRemote']) {
                $label .= ' [HO]';
            }
            $blockParts[] = $label;
        }
        $blocksText = implode(', ', $blockParts);

        $breakParts = [];
        foreach ($breakIntervals as $b) {
            $bEndPart = $b['end'] ?? 'offen';
            if ($b['endsNextDay']) {
                $bEndPart .= ' (+1)';
            }
            $breakParts[] = sprintf('%s-%s', $b['start'], $bEndPart);
        }
        if ($breakParts !== []) {
            $breaksText = sprintf('Pausen: %s (%d min)', implode(', ', $breakParts), $rawStampedBreakMinutes);
        } elseif ($rawStampedBreakMinutes > 0) {
            $breaksText = sprintf('Pausen: %d min', $rawStampedBreakMinutes);
        } else {
            $breaksText = 'Pausen: keine gestempelt';
        }

        if ($isOpenStatus) {
            $status = TimeTrackingDayPreview::STATUS_OPEN_PUNCH;
            $statusLabel = $openSince !== null
                ? sprintf('Offene Stempelung ab %s Uhr (nicht ausgestempelt)', $openSince)
                : 'Offene Stempelung (nicht ausgestempelt)';
            $summaryText = $blocksText !== ''
                ? sprintf('%s (%s) | %s', $statusLabel, $blocksText, $breaksText)
                : $statusLabel;
        } else {
            $status = TimeTrackingDayPreview::STATUS_CHECKED_OUT;
            $statusLabel = $hasSpilloverFromPreviousDay && $record === null
                ? 'Nachtschicht-Anteil (Vortag)'
                : 'Ausgestempelt';
            $summaryText = sprintf('Aktuell gestempelt am %s: %s | %s', $dateGerman, $blocksText, $breaksText);
        }

        return new TimeTrackingDayPreview(
            dateIso: $trimmedDate,
            dateGerman: $dateGerman,
            status: $status,
            statusLabel: $statusLabel,
            openSince: $openSince,
            workBlocks: $workBlocks,
            breakIntervals: $breakIntervals,
            rawStampedBreakMinutes: $rawStampedBreakMinutes,
            effectiveBreakMinutes: $effectiveBreakMinutes,
            netMinutes: $netMinutes,
            netFormatted: $netFormatted,
            plannedShiftSummary: $plannedShiftSummary,
            hasStampedData: true,
            suggestedStart: $suggestedStart,
            suggestedEnd: $suggestedEnd,
            suggestedBreakMinutes: $suggestedBreakMinutes,
            summaryText: $summaryText,
            suggestedEndsNextDay: $suggestedEndsNextDay,
        );
    }
}
