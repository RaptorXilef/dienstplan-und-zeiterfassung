<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Application\Support;

use App\AbsenceRequests\Application\Port\AbsenceRequestRepositoryInterface;
use App\AbsenceRequests\Domain\AbsenceRangeSegment;
use App\AbsenceRequests\Domain\AbsenceRangeSplitter;
use App\AbsenceRequests\Domain\AbsenceRequestStatus;
use App\AbsenceRequests\Domain\SickLeaveType;
use App\AbsenceRequests\Domain\WorkdayRangeExpander;
use App\AbsenceRequests\Domain\WorkdaySlot;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\AbsenceRequestEntity;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\IdGeneratorInterface;
use App\SharedKernel\Domain\StaffId;

/**
 * Automatically resolves overlapping Pending, Approved, and CancellationRequested absence requests
 * when a sick report (KA/KK/KO/K) is submitted for the same employee.
 *
 * - Full overlap: marks the existing request Cancelled with an encrypted audit note.
 * - Partial overlap: marks the original request Cancelled and creates cleanly split replacement
 *   segment request(s) preserving type, custom code, note, and approval metadata.
 */
final readonly class SickLeaveAbsenceOverrideService
{
    public function __construct(
        private AbsenceRequestRepositoryInterface $absenceRequestRepository,
        private IdGeneratorInterface $idGenerator,
        private WorkdayRangeExpander $rangeExpander = new WorkdayRangeExpander(),
        private AbsenceRangeSplitter $rangeSplitter = new AbsenceRangeSplitter(),
    ) {
    }

    /**
     * @param list<WorkdaySlot>                          $sickWorkdays
     * @param array<int, array<int, array<int, string>>> $noticesByYearWeek
     *
     * @return list<string>
     */
    public function resolveOverlappingRequests(
        FacilityId $facilityId,
        StaffId $staffId,
        SickLeaveType $sickLeaveType,
        \DateTimeImmutable $sickStartDate,
        \DateTimeImmutable $sickEndDate,
        array $sickWorkdays,
        array $noticesByYearWeek,
        \DateTimeImmutable $now,
    ): array {
        /** @var array<string, true> $sickDateSet */
        $sickDateSet = [];
        foreach ($sickWorkdays as $slot) {
            $sickDateSet[$slot->dateIso] = true;
        }

        if ($sickDateSet === []) {
            return [];
        }

        $overlappingRequests = $this->absenceRequestRepository->findActiveOverlappingForStaff(
            facilityId: $facilityId,
            staffId: $staffId,
            fromDate: $sickStartDate,
            toDate: $sickEndDate,
        );

        /** @var list<string> $summaries */
        $summaries = [];

        foreach ($overlappingRequests as $existing) {
            $existingWorkdays = $this->rangeExpander->expand(
                $existing->getStartDateIso(),
                $existing->getEndDateIso(),
                $noticesByYearWeek,
            );
            $split = $this->rangeSplitter->split($existingWorkdays, $sickDateSet);
            if (!$split->hasOverlap()) {
                continue;
            }

            $label = $existing->getEffectiveLabel();
            $origRangeLabel = $this->formatDateRange($existing->getStartDate(), $existing->getEndDate());
            $overlapDatesLabel = $this->formatOverlapDatesLabel($split->overlappingDates);
            $sickLabel = $sickLeaveType->label();
            $wasPending = $existing->getStatus() === AbsenceRequestStatus::Pending;
            $wasCancellationRequested = $existing->getStatus() === AbsenceRequestStatus::CancellationRequested;

            if ($split->isFullOverlap()) {
                $auditReason = sprintf(
                    'Automatisch storniert wegen Krankmeldung (%s) am %s.',
                    $sickLabel,
                    $overlapDatesLabel,
                );
                $existing->cancelDueToSickLeave($now, $auditReason);
                $this->absenceRequestRepository->save($existing);

                if ($wasPending) {
                    $summaries[] = sprintf(
                        'Offener Antrag (%s am %s) wurde automatisch storniert.',
                        $label,
                        $origRangeLabel,
                    );
                } else {
                    $message = sprintf(
                        'Bestehender Antrag (%s am %s) wurde automatisch ersetzt und wieder gutgeschrieben.',
                        $label,
                        $origRangeLabel,
                    );
                    if ($wasCancellationRequested) {
                        $message .= ' Offener Ruecknahme-Antrag wurde automatisch abgeschlossen.';
                    }
                    $summaries[] = $message;
                }

                continue;
            }

            $segmentLabels = array_map(
                static fn (AbsenceRangeSegment $segment): string => $segment->formatGermanRange(),
                $split->remainingSegments,
            );
            $segmentsText = implode(', ', $segmentLabels);

            $auditReason = sprintf(
                'Automatisch angepasst wegen Krankmeldung (%s) am %s. Verbleibend: %s.',
                $sickLabel,
                $overlapDatesLabel,
                $segmentsText,
            );
            $existing->cancelDueToSickLeave($now, $auditReason);
            $this->absenceRequestRepository->save($existing);

            foreach ($split->remainingSegments as $segment) {
                $segStart = WorkdayRangeExpander::parseIsoDate($segment->startDateIso, 'Startdatum');
                $segEnd = WorkdayRangeExpander::parseIsoDate($segment->endDateIso, 'Enddatum');

                $replacement = new AbsenceRequestEntity(
                    id: $this->idGenerator->generateUuidV7(),
                    facilityId: $existing->getFacilityId(),
                    staffId: $existing->getStaffId(),
                    requestedByUserId: $existing->getRequestedByUserId(),
                    type: $existing->getType(),
                    startDate: $segStart,
                    endDate: $segEnd,
                    startHour: $existing->getStartHour(),
                    startMinute: $existing->getStartMinute(),
                    endHour: $existing->getEndHour(),
                    endMinute: $existing->getEndMinute(),
                    employeeNote: $existing->getEmployeeNote(),
                    quotaExceededAtSubmission: $existing->isQuotaExceededAtSubmission(),
                    quotaWarningSummary: $existing->getQuotaWarningSummary(),
                    createdAt: $existing->getCreatedAt(),
                    customCode: $existing->getCustomCode(),
                    customCodeLabel: $existing->getCustomCodeLabel(),
                );

                if (!$wasPending) {
                    $replacement->approve(
                        decidedByUserId: $existing->getDecidedByUserId(),
                        decidedByDisplayName: $existing->getDecidedByDisplayName() ?? 'System (Anpassung)',
                        decidedAt: $existing->getDecidedAt() ?? $now,
                        decisionReason: $existing->getDecisionReason(),
                    );
                    if ($wasCancellationRequested) {
                        $replacement->requestCancellation(
                            requestedAt: $existing->getCancellationRequestedAt() ?? $now,
                            reason: $existing->getCancellationReason(),
                        );
                    }
                }

                $this->absenceRequestRepository->save($replacement);
            }

            if ($wasPending) {
                $summaries[] = sprintf(
                    'Offener Antrag (%s, %s) wurde automatisch angepasst (verbleibend: %s).',
                    $label,
                    $origRangeLabel,
                    $segmentsText,
                );
            } else {
                $message = sprintf(
                    'Bestehender Antrag (%s, %s) wurde automatisch angepasst (verbleibend: %s); %s wurde wieder gutgeschrieben.',
                    $label,
                    $origRangeLabel,
                    $segmentsText,
                    $overlapDatesLabel,
                );
                if ($wasCancellationRequested) {
                    $message .= ' Offener Ruecknahme-Antrag bleibt fuer die verbleibenden Tage bestehen.';
                }
                $summaries[] = $message;
            }
        }

        return $summaries;
    }

    private function formatDateRange(\DateTimeImmutable $start, \DateTimeImmutable $end): string
    {
        $startStr = $start->format('d.m.Y');
        $endStr = $end->format('d.m.Y');

        return $startStr === $endStr ? $startStr : sprintf('%s - %s', $startStr, $endStr);
    }

    /**
     * @param list<string> $isoDates
     */
    private function formatOverlapDatesLabel(array $isoDates): string
    {
        $count = count($isoDates);
        if ($count === 0) {
            return '';
        }

        if ($count <= 3) {
            $formatted = array_map(
                static fn (string $iso): string => WorkdayRangeExpander::parseIsoDate($iso, 'Datum')->format('d.m.Y'),
                $isoDates,
            );

            return implode(', ', $formatted);
        }

        $first = WorkdayRangeExpander::parseIsoDate($isoDates[0], 'Datum')->format('d.m.Y');
        $last = WorkdayRangeExpander::parseIsoDate($isoDates[$count - 1], 'Datum')->format('d.m.Y');

        return sprintf('%s - %s (%d Werktage)', $first, $last, $count);
    }
}
