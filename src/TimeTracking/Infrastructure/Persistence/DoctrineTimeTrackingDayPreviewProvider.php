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

        if ($record !== null) {
            foreach ($record->getSegments() as $segment) {
                $startFormatted = $segment->startAt->format('H:i');
                $endFormatted = $segment->endAt?->format('H:i');
                $isOpen = $segment->isOpen();
                if ($isOpen) {
                    $hasOpenSegment = true;
                    $openSince ??= $startFormatted;
                }

                $workBlocks[] = [
                    'start' => $startFormatted,
                    'end' => $endFormatted,
                    'workLocation' => $segment->workLocation->value,
                    'isRemote' => $segment->workLocation->isRemote(),
                    'isOpen' => $isOpen,
                ];
            }

            foreach ($record->getBreaks() as $breakInterval) {
                $breakIntervals[] = [
                    'start' => $breakInterval->startAt->format('H:i'),
                    'end' => $breakInterval->endAt?->format('H:i'),
                    'durationMinutes' => $breakInterval->durationMinutes(),
                    'isOpen' => $breakInterval->isOpen(),
                ];
            }
        }

        if ($record === null || ($record->getStatus() === PunchSessionStatus::NotStarted && $workBlocks === [])) {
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
            );
        }

        $isOpenStatus = $hasOpenSegment
            || $record->getStatus() === PunchSessionStatus::Working
            || $record->getStatus() === PunchSessionStatus::OnBreak;

        if ($isOpenStatus && $openSince === null && $workBlocks !== []) {
            $openSince = $workBlocks[count($workBlocks) - 1]['start'];
        }

        $sumBreakMinutes = 0;
        foreach ($breakIntervals as $b) {
            $sumBreakMinutes += $b['durationMinutes'];
        }

        $rawStampedBreakMinutes = $record->getRawStampedBreakMinutes() > 0
            ? $record->getRawStampedBreakMinutes()
            : ($sumBreakMinutes > 0 ? $sumBreakMinutes : $record->getStampedBreakMinutes());
        $effectiveBreakMinutes = $record->getEffectiveBreakMinutes();

        $netMinutes = $isOpenStatus ? null : $record->getNetMinutes();
        $netFormatted = $netMinutes !== null
            ? sprintf('%02d:%02d h', intdiv($netMinutes, 60), $netMinutes % 60)
            : null;

        $suggestedStart = $workBlocks !== [] ? $workBlocks[0]['start'] : $plannedShift?->formatBlock1Start();
        $suggestedEnd = null;
        for ($i = count($workBlocks) - 1; $i >= 0; --$i) {
            if ($workBlocks[$i]['end'] !== null) {
                $suggestedEnd = $workBlocks[$i]['end'];
                break;
            }
        }
        $suggestedEnd ??= $plannedShift?->formatFinalEnd();
        $suggestedBreakMinutes = $rawStampedBreakMinutes > 0 ? $rawStampedBreakMinutes : $effectiveBreakMinutes;

        $blockParts = [];
        foreach ($workBlocks as $block) {
            $label = sprintf('%s-%s', $block['start'], $block['end'] ?? 'offen');
            if ($block['isRemote']) {
                $label .= ' [HO]';
            }
            $blockParts[] = $label;
        }
        $blocksText = implode(', ', $blockParts);

        $breakParts = [];
        foreach ($breakIntervals as $b) {
            $breakParts[] = sprintf('%s-%s', $b['start'], $b['end'] ?? 'offen');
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
            $statusLabel = 'Ausgestempelt';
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
        );
    }
}
