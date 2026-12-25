<?php

declare(strict_types=1);

namespace App\TimeTracking\Domain;

use App\SharedKernel\Domain\WorkLocation;
use App\ShiftPlanning\Domain\BreakCalculationMode;

final readonly class SameDayBillingAdjustmentPolicy
{
    public const int MIN_REASON_LENGTH = 3;
    public const int MAX_REASON_LENGTH = 500;

    public function __construct(
        private TrackedWorkTimeCalculator $calculator = new TrackedWorkTimeCalculator(),
    ) {
    }

    /**
     * Validates and applies a same-day employee billing adjustment strictly within immutable physical presence bounds.
     *
     * @param list<TimeInterval>       $currentBilledSegments
     * @param list<TimeInterval>       $physicalSegments
     * @param list<TimeInterval>       $breaks
     * @param array<int, WorkLocation> $requestedSegmentWorkLocations
     */
    public function adjust(
        \DateTimeImmutable $workDate,
        \DateTimeImmutable $today,
        \DateTimeImmutable $now,
        PunchSessionStatus $status,
        TimeEntryConfirmationStatus $confirmationStatus,
        array $currentBilledSegments,
        array $physicalSegments,
        array $breaks,
        ?\DateTimeImmutable $requestedBillingStart,
        ?\DateTimeImmutable $requestedBillingEnd,
        bool $truthfulnessConfirmed,
        string $reason,
        bool $isMinor,
        BreakCalculationMode $breakMode,
        int $breakGracePeriodMinutes = 0,
        bool $spontaneousOvertimeWithoutBreak = false,
        ?string $spontaneousOvertimeReason = null,
        ?int $plannedGrossMinutes = null,
        ?int $overrideStampedBreakMinutes = null,
        array $requestedSegmentWorkLocations = [],
    ): SameDayBillingAdjustmentResult {
        $todayIso = $today->format('Y-m-d');
        if ($workDate->format('Y-m-d') !== $todayIso) {
            throw new SameDayBillingAdjustmentValidationException('Die tagesgleiche Eigenanpassung ist ausschliesslich am aktuellen Arbeitstag moeglich. Fuer vergangene Tage nutzen Sie bitte den Zeitkorrektur-Antrag.');
        }

        if (
            $confirmationStatus === TimeEntryConfirmationStatus::PendingEmployeeConfirmation
            || $confirmationStatus === TimeEntryConfirmationStatus::DisputedByEmployee
        ) {
            throw new SameDayBillingAdjustmentValidationException('Fuer diesen Tag liegt eine offene Leitungs-Korrektur vor. Bitte bestaetigen oder klaeren Sie diese zuerst.');
        }

        if ($status === PunchSessionStatus::NotStarted || $physicalSegments === [] || $currentBilledSegments === []) {
            throw new SameDayBillingAdjustmentValidationException('Es liegt heute noch kein physischer Check-in vor.');
        }

        if (!$truthfulnessConfirmed) {
            throw new SameDayBillingAdjustmentValidationException('Bitte bestaetigen Sie, dass Sie in dem angepassten Zeitraum tatsaechlich gearbeitet haben.');
        }

        $trimmedReason = trim($reason);
        if (mb_strtolower($trimmedReason) === mb_strtolower(TimeTrackingReasonPresets::PRESET_OTHER)) {
            throw new SameDayBillingAdjustmentValidationException(sprintf('Bei Auswahl von "Sonstiges" ist eine eigene Begruendung erforderlich (mind. %d Zeichen).', self::MIN_REASON_LENGTH));
        }

        $reasonLength = mb_strlen($trimmedReason);
        if ($reasonLength < self::MIN_REASON_LENGTH) {
            throw new SameDayBillingAdjustmentValidationException(sprintf('Bitte geben Sie eine Begruendung an (mind. %d Zeichen).', self::MIN_REASON_LENGTH));
        }

        if ($reasonLength > self::MAX_REASON_LENGTH) {
            throw new SameDayBillingAdjustmentValidationException(sprintf('Die Begruendung darf hoechstens %d Zeichen lang sein.', self::MAX_REASON_LENGTH));
        }

        $firstBilled = $currentBilledSegments[0];
        $lastBilledIndex = count($currentBilledSegments) - 1;
        $lastBilled = $currentBilledSegments[$lastBilledIndex];
        $isCheckedOut = $status === PunchSessionStatus::CheckedOut && !$lastBilled->isOpen();

        $physicalFirstCheckIn = $physicalSegments[0]->startAt;
        $physicalLastSegment = $physicalSegments[count($physicalSegments) - 1];
        $physicalLastCheckOut = $physicalLastSegment->endAt;

        if ($requestedBillingEnd !== null && !$isCheckedOut) {
            throw new SameDayBillingAdjustmentValidationException('Das Abrechnungsende kann erst nach dem Auschecken angepasst werden.');
        }

        $newBillingStart = $requestedBillingStart ?? $firstBilled->startAt;
        $newBillingEnd = $isCheckedOut ? ($requestedBillingEnd ?? $lastBilled->endAt) : null;

        if ($newBillingStart->format('Y-m-d') !== $todayIso) {
            throw new SameDayBillingAdjustmentValidationException('Der Abrechnungsbeginn muss am heutigen Arbeitstag liegen.');
        }

        if ($newBillingStart < $physicalFirstCheckIn) {
            throw new SameDayBillingAdjustmentValidationException(sprintf('Der Abrechnungsbeginn darf nicht vor Ihrem physischen Check-in (%s Uhr) liegen.', $physicalFirstCheckIn->format('H:i')));
        }

        if ($isCheckedOut) {
            if ($physicalLastCheckOut === null || $newBillingStart > $physicalLastCheckOut) {
                throw new SameDayBillingAdjustmentValidationException('Der Abrechnungsbeginn darf nicht nach Ihrem physischen Check-out liegen.');
            }
        } elseif ($newBillingStart > $now) {
            throw new SameDayBillingAdjustmentValidationException(sprintf('Der Abrechnungsbeginn darf nicht nach der aktuellen Uhrzeit (%s Uhr) liegen.', $now->format('H:i')));
        }

        if (count($currentBilledSegments) > 1 && $firstBilled->endAt !== null && $newBillingStart > $firstBilled->endAt) {
            throw new SameDayBillingAdjustmentValidationException(sprintf('Der Abrechnungsbeginn darf nicht nach dem Ende des ersten Arbeitsblocks (%s Uhr) liegen.', $firstBilled->endAt->format('H:i')));
        }

        $firstBreakStart = $this->findFirstBreakStart($breaks);
        if ($firstBreakStart !== null && $newBillingStart > $firstBreakStart) {
            throw new SameDayBillingAdjustmentValidationException(sprintf('Der Abrechnungsbeginn darf nicht nach Beginn der ersten Pause (%s Uhr) liegen.', $firstBreakStart->format('H:i')));
        }

        if ($isCheckedOut && $newBillingEnd !== null) {
            if ($newBillingEnd->format('Y-m-d') !== $todayIso) {
                throw new SameDayBillingAdjustmentValidationException('Das Abrechnungsende muss am heutigen Arbeitstag liegen.');
            }

            if ($newBillingEnd > $physicalLastCheckOut) {
                throw new SameDayBillingAdjustmentValidationException(sprintf('Das Abrechnungsende darf nicht nach Ihrem physischen Check-out (%s Uhr) liegen.', $physicalLastCheckOut->format('H:i')));
            }

            if ($newBillingEnd < $newBillingStart) {
                throw new SameDayBillingAdjustmentValidationException('Das Abrechnungsende darf nicht vor dem Abrechnungsbeginn liegen.');
            }

            if (count($currentBilledSegments) > 1 && $newBillingEnd < $lastBilled->startAt) {
                throw new SameDayBillingAdjustmentValidationException(sprintf('Das Abrechnungsende darf nicht vor dem Beginn des letzten Arbeitsblocks (%s Uhr) liegen.', $lastBilled->startAt->format('H:i')));
            }

            $lastBreakEnd = $this->findLastBreakEnd($breaks);
            if ($lastBreakEnd !== null && $newBillingEnd < $lastBreakEnd) {
                throw new SameDayBillingAdjustmentValidationException(sprintf('Das Abrechnungsende darf nicht vor dem Ende der letzten Pause (%s Uhr) liegen.', $lastBreakEnd->format('H:i')));
            }
        }

        $startChanged = $newBillingStart->getTimestamp() !== $firstBilled->startAt->getTimestamp();
        $endChanged = $isCheckedOut
            && $newBillingEnd !== null
            && $lastBilled->endAt !== null
            && $newBillingEnd->getTimestamp() !== $lastBilled->endAt->getTimestamp();

        $locationChanged = false;
        foreach ($currentBilledSegments as $segIdx => $segment) {
            if (isset($requestedSegmentWorkLocations[$segIdx]) && $requestedSegmentWorkLocations[$segIdx] !== $segment->workLocation) {
                $locationChanged = true;
                break;
            }
        }

        if (!$startChanged && !$endChanged && !$locationChanged) {
            throw new SameDayBillingAdjustmentValidationException('Bitte aendern Sie mindestens den Abrechnungsbeginn, das Abrechnungsende oder den Arbeitsort.');
        }

        $adjustedSegments = $currentBilledSegments;
        if (count($adjustedSegments) === 1) {
            $adjustedSegments[0] = new TimeInterval(
                $newBillingStart,
                $isCheckedOut ? $newBillingEnd : $firstBilled->endAt,
                $requestedSegmentWorkLocations[0] ?? $firstBilled->workLocation,
            );
        } else {
            $adjustedSegments[0] = new TimeInterval(
                $newBillingStart,
                $firstBilled->endAt,
                $requestedSegmentWorkLocations[0] ?? $firstBilled->workLocation,
            );
            for ($idx = 1; $idx < $lastBilledIndex; ++$idx) {
                if (isset($requestedSegmentWorkLocations[$idx])) {
                    $adjustedSegments[$idx] = $adjustedSegments[$idx]->withWorkLocation($requestedSegmentWorkLocations[$idx]);
                }
            }
            if ($isCheckedOut) {
                $adjustedSegments[$lastBilledIndex] = new TimeInterval(
                    $lastBilled->startAt,
                    $newBillingEnd,
                    $requestedSegmentWorkLocations[$lastBilledIndex] ?? $lastBilled->workLocation,
                );
            } elseif (isset($requestedSegmentWorkLocations[$lastBilledIndex])) {
                $adjustedSegments[$lastBilledIndex] = $adjustedSegments[$lastBilledIndex]->withWorkLocation($requestedSegmentWorkLocations[$lastBilledIndex]);
            }
        }

        $effectiveOvertimeReason = $spontaneousOvertimeReason !== null && trim($spontaneousOvertimeReason) !== ''
            ? $spontaneousOvertimeReason
            : $trimmedReason;

        $effectiveOverrideBreak = ($breaks === [] && $overrideStampedBreakMinutes !== null && $overrideStampedBreakMinutes > 0)
            ? $overrideStampedBreakMinutes
            : null;

        $adjustedSegments = array_values($adjustedSegments);

        $calculation = $this->calculator->calculate(
            segments: $adjustedSegments,
            breaks: $breaks,
            isMinor: $isMinor,
            breakMode: $breakMode,
            overrideStampedBreakMinutes: $effectiveOverrideBreak,
            breakGracePeriodMinutes: $breakGracePeriodMinutes,
            spontaneousOvertimeWithoutBreak: $spontaneousOvertimeWithoutBreak,
            spontaneousOvertimeReason: $effectiveOvertimeReason,
            plannedGrossMinutes: $plannedGrossMinutes,
        );

        return new SameDayBillingAdjustmentResult(
            adjustedSegments: $adjustedSegments,
            previousBillingStart: $firstBilled->startAt,
            newBillingStart: $newBillingStart,
            newBillingEnd: $newBillingEnd,
            calculation: $calculation,
            confirmedReason: $trimmedReason,
        );
    }

    /**
     * @param list<TimeInterval> $breaks
     */
    private function findFirstBreakStart(array $breaks): ?\DateTimeImmutable
    {
        $earliest = null;
        foreach ($breaks as $breakInterval) {
            if ($earliest === null || $breakInterval->startAt < $earliest) {
                $earliest = $breakInterval->startAt;
            }
        }

        return $earliest;
    }

    /**
     * @param list<TimeInterval> $breaks
     */
    private function findLastBreakEnd(array $breaks): ?\DateTimeImmutable
    {
        $latest = null;
        foreach ($breaks as $breakInterval) {
            $boundary = $breakInterval->endAt ?? $breakInterval->startAt;
            if ($latest === null || $boundary > $latest) {
                $latest = $boundary;
            }
        }

        return $latest;
    }
}
