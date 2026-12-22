<?php

declare(strict_types=1);

namespace App\TimeTracking\Application\View;

use App\SharedKernel\Domain\Minutes;
use App\SharedKernel\Domain\Timeline\DayWorkTimelineView;
use App\SharedKernel\Domain\WorkLocation;
use App\TimeTracking\Domain\PunchSessionStatus;
use App\TimeTracking\Domain\TimeInterval;
use App\TimeTracking\Infrastructure\Persistence\Entity\TimeRecordEntity;
use App\TimeTracking\Infrastructure\Persistence\Entity\TimeRecordRevisionEntity;

final readonly class TimeRecordViewFormatter
{
    /**
     * @param list<TimeRecordRevisionEntity> $revisions
     */
    public function formatRecord(
        TimeRecordEntity $record,
        string $staffDisplayName,
        ?string $areaId,
        ?string $areaName,
        bool $canEdit,
        bool $canRespond,
        array $revisions = [],
        ?DayWorkTimelineView $dayTimeline = null,
    ): TimeRecordView {
        $segments = $record->getSegments();
        $physicalSegments = $record->getPhysicalSegments();
        $breaks = $record->getBreaks();

        $firstSegment = $segments[0] ?? null;
        $secondSegment = $segments[1] ?? null;

        $activeSinceIso = null;
        if ($record->getStatus() === PunchSessionStatus::OnBreak && $breaks !== []) {
            $lastBreak = $breaks[count($breaks) - 1];
            if ($lastBreak->isOpen()) {
                $activeSinceIso = $lastBreak->startAt->format(\DateTimeInterface::ATOM);
            }
        } elseif ($record->getStatus() === PunchSessionStatus::Working && $physicalSegments !== []) {
            $lastSegment = $physicalSegments[count($physicalSegments) - 1];
            if ($lastSegment->isOpen()) {
                $activeSinceIso = $lastSegment->startAt->format(\DateTimeInterface::ATOM);
            }
        } elseif ($record->getStatus() === PunchSessionStatus::Working && $segments !== []) {
            $lastSegment = $segments[count($segments) - 1];
            if ($lastSegment->isOpen()) {
                $activeSinceIso = $lastSegment->startAt->format(\DateTimeInterface::ATOM);
            }
        }

        $billedSummary = $this->formatSegments($segments);
        $physicalSummary = $this->formatSegments($physicalSegments);
        $hasPhysicalDeviation = $physicalSummary !== '-' && $physicalSummary !== $billedSummary;
        $rawStampedBreak = $record->getRawStampedBreakMinutes() > 0
            ? $record->getRawStampedBreakMinutes()
            : $record->getStampedBreakMinutes();

        $topUp = max(0, $record->getEffectiveBreakMinutes() - $record->getStampedBreakMinutes());

        $formattedRevisions = array_map(
            $this->formatRevision(...),
            $revisions,
        );
        $hasSameDaySelfAdjustment = false;
        foreach ($formattedRevisions as $formattedRevision) {
            if ($formattedRevision->isEmployeeSameDayAdjustment) {
                $hasSameDaySelfAdjustment = true;
                break;
            }
        }

        $hasRemoteWork = false;
        $remoteWorkMinutes = 0;
        $segmentsDetail = [];
        foreach ($segments as $segIdx => $segment) {
            if ($segment->workLocation->isRemote()) {
                $hasRemoteWork = true;
                $remoteWorkMinutes += $segment->durationMinutes();
            }
            $endsNextDay = $segment->endAt !== null
                && $segment->endAt->format('Y-m-d') > $segment->startAt->format('Y-m-d');
            $segmentsDetail[] = [
                'index' => $segIdx,
                'start' => $segment->startAt->format('H:i'),
                'end' => $segment->endAt !== null ? $segment->endAt->format('H:i') : 'offen',
                'workLocation' => $segment->workLocation,
                'endsNextDay' => $endsNextDay,
            ];
        }

        $block1EndsNextDay = $firstSegment !== null
            && $firstSegment->endAt !== null
            && $firstSegment->endAt->format('Y-m-d') > $firstSegment->startAt->format('Y-m-d');
        $block2EndsNextDay = $secondSegment !== null
            && $secondSegment->endAt !== null
            && $secondSegment->endAt->format('Y-m-d') > $secondSegment->startAt->format('Y-m-d');

        return new TimeRecordView(
            id: $record->getId(),
            staffId: $record->getStaffIdString(),
            staffDisplayName: $staffDisplayName,
            areaId: $areaId,
            areaName: $areaName,
            workDateIso: $record->getWorkDateIso(),
            workDateLabel: $record->getWorkDate()->format('d.m.Y'),
            status: $record->getStatus(),
            segmentsSummary: $billedSummary,
            block1Start: $firstSegment?->startAt->format('H:i'),
            block1End: $firstSegment?->endAt?->format('H:i'),
            block2Start: $secondSegment?->startAt->format('H:i'),
            block2End: $secondSegment?->endAt?->format('H:i'),
            stampedBreakMinutes: $record->getStampedBreakMinutes(),
            effectiveBreakMinutes: $record->getEffectiveBreakMinutes(),
            statutoryBreakTopUpMinutes: $topUp,
            grossMinutes: $record->getGrossMinutes(),
            grossFormatted: Minutes::fromInt($record->getGrossMinutes())->format(),
            netMinutes: $record->getNetMinutes(),
            netFormatted: Minutes::fromInt($record->getNetMinutes())->format(),
            wasRetroactivelyEdited: $record->wasRetroactivelyEdited(),
            confirmationStatus: $record->getConfirmationStatus(),
            employeeDisputeNote: $record->getEmployeeDisputeNote(),
            confirmedAtFormatted: $record->getConfirmedAt()?->format('d.m.Y H:i'),
            activeSinceIso: $activeSinceIso,
            canEdit: $canEdit,
            canRespond: $canRespond,
            revisions: $formattedRevisions,
            physicalSegmentsSummary: $physicalSummary,
            hasPhysicalDeviation: $hasPhysicalDeviation,
            rawStampedBreakMinutes: $rawStampedBreak,
            appliedBreakGraceMinutes: $record->getAppliedBreakGraceMinutes(),
            plannedShiftSummary: $record->getPlannedShiftSummary(),
            billingStartChoice: $record->getBillingStartChoice(),
            billingEndChoice: $record->getBillingEndChoice(),
            spontaneousOvertimeWithoutBreak: $record->isSpontaneousOvertimeWithoutBreak(),
            spontaneousOvertimeReason: $record->getSpontaneousOvertimeReason(),
            spontaneousOvertimeMinutes: $record->getSpontaneousOvertimeMinutes(),
            statutoryBreakWarningTriggered: $record->isStatutoryBreakWarningTriggered(),
            earlyStartReason: $record->getEarlyStartReason(),
            earlyStartMinutes: $record->getEarlyStartMinutes(),
            hasSameDaySelfAdjustment: $hasSameDaySelfAdjustment,
            block1WorkLocation: $firstSegment !== null ? $firstSegment->workLocation : WorkLocation::OnSite,
            block2WorkLocation: $secondSegment?->workLocation,
            hasRemoteWork: $hasRemoteWork,
            remoteWorkMinutes: $remoteWorkMinutes,
            segmentsDetail: $segmentsDetail,
            dayTimeline: $dayTimeline,
            block1EndsNextDay: $block1EndsNextDay,
            block2EndsNextDay: $block2EndsNextDay,
        );
    }

    public function formatRevision(TimeRecordRevisionEntity $revision): TimeRecordRevisionView
    {
        $decision = $revision->getEmployeeDecision();
        $decisionLabel = match ($decision) {
            TimeRecordRevisionEntity::DECISION_CONFIRMED => 'Bestaetigt',
            TimeRecordRevisionEntity::DECISION_DISPUTED => 'Rueckfrage / Einspruch',
            default => null,
        };

        $revisionType = $revision->getRevisionType();
        $isEmployeeSelfAdjustment = $revision->isEmployeeSameDayAdjustment();
        $revisionTypeLabel = $isEmployeeSelfAdjustment
            ? 'Tagesgleiche Eigenanpassung innerhalb Anwesenheit'
            : 'Leitungs-Korrektur';

        return new TimeRecordRevisionView(
            id: $revision->getId(),
            editedByDisplayName: $revision->getEditedByDisplayName(),
            editedAtFormatted: $revision->getEditedAt()->format('d.m.Y H:i'),
            reason: $revision->getReason(),
            previousSummary: $this->formatSnapshot($revision->getPreviousSnapshotJson()),
            newSummary: $this->formatSnapshot($revision->getNewSnapshotJson()),
            employeeDecision: $decision,
            employeeDecisionLabel: $decisionLabel,
            employeeDecisionNote: $revision->getEmployeeDecisionNote(),
            employeeDecidedAtFormatted: $revision->getEmployeeDecidedAt()?->format('d.m.Y H:i'),
            revisionType: $revisionType,
            revisionTypeLabel: $revisionTypeLabel,
            isEmployeeSameDayAdjustment: $isEmployeeSelfAdjustment,
        );
    }

    /**
     * @param list<TimeInterval> $segments
     */
    private function formatSegments(array $segments): string
    {
        if ($segments === []) {
            return '-';
        }

        $parts = [];
        foreach ($segments as $segment) {
            $start = $segment->startAt->format('H:i');
            if ($segment->endAt !== null) {
                $end = $segment->endAt->format('H:i');
                if ($segment->endAt->format('Y-m-d') > $segment->startAt->format('Y-m-d')) {
                    $end .= ' (+1)';
                }
            } else {
                $end = 'offen';
            }
            $parts[] = $start.'-'.$end;
        }

        return implode(', ', $parts);
    }

    /**
     * @param list<TimeInterval> $segments
     */
    private function formatSegmentsWithLocation(array $segments): string
    {
        if ($segments === []) {
            return '-';
        }

        $parts = [];
        foreach ($segments as $segment) {
            $start = $segment->startAt->format('H:i');
            if ($segment->endAt !== null) {
                $end = $segment->endAt->format('H:i');
                if ($segment->endAt->format('Y-m-d') > $segment->startAt->format('Y-m-d')) {
                    $end .= ' (+1)';
                }
            } else {
                $end = 'offen';
            }
            $suffix = $segment->workLocation->isRemote() ? ' [HO]' : '';
            $parts[] = $start.'-'.$end.$suffix;
        }

        return implode(', ', $parts);
    }

    /**
     * @param array<string, mixed>|null $snapshot
     */
    private function formatSnapshot(?array $snapshot): string
    {
        if ($snapshot === null) {
            return 'Kein vorheriger Eintrag (nachgetragen)';
        }

        $rawSegments = $snapshot['segments'] ?? [];
        $intervals = [];
        if (is_array($rawSegments)) {
            foreach ($rawSegments as $rawSegment) {
                if (is_array($rawSegment)) {
                    try {
                        $intervals[] = TimeInterval::fromArray($rawSegment);
                    } catch (\InvalidArgumentException) {
                        // ignore malformed historical item
                    }
                }
            }
        }

        $segmentsText = $this->formatSegmentsWithLocation($intervals);
        $rawBreak = $snapshot['effectiveBreakMinutes'] ?? ($snapshot['stampedBreakMinutes'] ?? 0);
        $rawNet = $snapshot['netMinutes'] ?? 0;
        $breakMinutes = is_int($rawBreak) ? $rawBreak : 0;
        $netMinutes = is_int($rawNet) ? $rawNet : 0;

        return sprintf(
            '%s | Pause: %d min | Netto: %s',
            $segmentsText,
            $breakMinutes,
            Minutes::fromInt($netMinutes)->format(),
        );
    }
}
