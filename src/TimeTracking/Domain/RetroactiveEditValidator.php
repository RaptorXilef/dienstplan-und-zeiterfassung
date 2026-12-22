<?php

declare(strict_types=1);

namespace App\TimeTracking\Domain;

final readonly class RetroactiveEditValidator
{
    public const int MIN_REASON_LENGTH = 5;

    /**
     * @param list<TimeInterval>|null $previousSegments
     * @param list<TimeInterval>|null $previousBreaks
     */
    public function validate(
        RetroactiveEditInput $input,
        ?array $previousSegments = null,
        ?array $previousBreaks = null,
        ?int $previousStampedBreakMinutes = null,
    ): void {
        $trimmedReason = trim($input->reason);
        if (mb_strlen($trimmedReason) < self::MIN_REASON_LENGTH) {
            throw new RetroactiveEditValidationException(sprintf('Bitte geben Sie eine Begruendung mit mindestens %d Zeichen an.', self::MIN_REASON_LENGTH));
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $input->workDate) !== 1) {
            throw new RetroactiveEditValidationException('Ungueltiges Datumsformat (erwartet JJJJ-MM-TT).');
        }

        if ($input->newSegments === []) {
            throw new RetroactiveEditValidationException('Mindestens ein abgeschlossener Arbeitszeitblock (Beginn und Ende) ist erforderlich.');
        }

        $workDateObj = \DateTimeImmutable::createFromFormat('!Y-m-d', $input->workDate);
        $nextDateIso = $workDateObj !== false ? $workDateObj->modify('+1 day')->format('Y-m-d') : $input->workDate;

        $grossMinutes = 0;
        $previousEnd = null;
        foreach ($input->newSegments as $segment) {
            if ($segment->endAt === null) {
                throw new RetroactiveEditValidationException('Jeder Arbeitszeitblock muss sowohl eine Start- als auch eine Endzeit enthalten.');
            }

            if ($segment->endAt <= $segment->startAt) {
                throw new RetroactiveEditValidationException('Die Endzeit eines Arbeitszeitblocks muss strikt nach der Startzeit liegen.');
            }

            if ($segment->startAt->format('Y-m-d') !== $input->workDate) {
                throw new RetroactiveEditValidationException('Alle Arbeitszeitbloecke muessen zum ausgewaehlten Arbeitstag gehoeren.');
            }

            if ($segment->endAt->format('Y-m-d') > $nextDateIso) {
                throw new RetroactiveEditValidationException('Eine nachtuebergreifende Schicht darf hoechstens am unmittelbaren Folgetag enden.');
            }

            if ($previousEnd !== null && $segment->startAt < $previousEnd) {
                throw new RetroactiveEditValidationException('Mehrere Arbeitszeitbloecke duerfen sich zeitlich nicht ueberschneiden.');
            }

            $grossMinutes += $segment->durationMinutes();
            $previousEnd = $segment->endAt;
        }

        if ($input->newStampedBreakMinutes < 0) {
            throw new RetroactiveEditValidationException('Die Pausenzeit darf nicht negativ sein.');
        }

        if ($input->newStampedBreakMinutes > $grossMinutes) {
            throw new RetroactiveEditValidationException('Die Pausenzeit darf die Brutto-Arbeitszeit nicht ueberschreiten.');
        }

        $previousBreakEnd = null;
        foreach ($input->newBreaks as $breakInterval) {
            if ($breakInterval->endAt === null) {
                throw new RetroactiveEditValidationException('Jedes Pausenintervall muss eine Start- und Endzeit enthalten.');
            }

            if ($breakInterval->endAt <= $breakInterval->startAt) {
                throw new RetroactiveEditValidationException('Das Pausenende muss strikt nach dem Pausenbeginn liegen.');
            }

            if ($previousBreakEnd !== null && $breakInterval->startAt < $previousBreakEnd) {
                throw new RetroactiveEditValidationException('Pausenintervalle duerfen sich nicht ueberschneiden.');
            }

            if (!$this->isWithinAnySegment($breakInterval, $input->newSegments)) {
                throw new RetroactiveEditValidationException('Jede Pause muss vollstaendig innerhalb eines Arbeitszeitblocks liegen.');
            }

            $previousBreakEnd = $breakInterval->endAt;
        }

        if (
            $previousSegments !== null
            && $previousStampedBreakMinutes !== null
            && $previousStampedBreakMinutes === $input->newStampedBreakMinutes
            && $this->intervalsEqual($previousSegments, $input->newSegments)
            && $this->intervalsEqual($previousBreaks ?? [], $input->newBreaks)
        ) {
            throw new RetroactiveEditValidationException('Es wurden keine Aenderungen an den Arbeits- oder Pausenzeiten vorgenommen.');
        }
    }

    /**
     * @param list<TimeInterval> $segments
     */
    private function isWithinAnySegment(TimeInterval $breakInterval, array $segments): bool
    {
        if ($breakInterval->endAt === null) {
            return false;
        }

        foreach ($segments as $segment) {
            if ($segment->endAt === null) {
                continue;
            }

            if ($breakInterval->startAt >= $segment->startAt && $breakInterval->endAt <= $segment->endAt) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<TimeInterval> $left
     * @param list<TimeInterval> $right
     */
    private function intervalsEqual(array $left, array $right): bool
    {
        if (count($left) !== count($right)) {
            return false;
        }

        foreach ($left as $index => $interval) {
            if (!$interval->equals($right[$index])) {
                return false;
            }
        }

        return true;
    }
}
