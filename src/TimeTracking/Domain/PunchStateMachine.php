<?php

declare(strict_types=1);

namespace App\TimeTracking\Domain;

use App\SharedKernel\Domain\WorkLocation;

final readonly class PunchStateMachine
{
    public function apply(
        PunchState $state,
        PunchAction $action,
        \DateTimeImmutable $now,
        WorkLocation $workLocation = WorkLocation::OnSite,
    ): PunchState {
        return match ($action) {
            PunchAction::CheckIn => $this->checkIn($state, $now, $workLocation),
            PunchAction::StartBreak => $this->startBreak($state, $now),
            PunchAction::EndBreak => $this->endBreak($state, $now),
            PunchAction::CheckOut => $this->checkOut($state, $now),
        };
    }

    public function checkIn(
        PunchState $state,
        \DateTimeImmutable $now,
        WorkLocation $workLocation = WorkLocation::OnSite,
    ): PunchState {
        if ($state->status !== PunchSessionStatus::NotStarted && $state->status !== PunchSessionStatus::CheckedOut) {
            throw new InvalidPunchTransitionException(sprintf('Einchecken ist im Status "%s" nicht moeglich.', $state->status->label()));
        }

        $segments = $state->segments;
        if ($segments !== []) {
            $lastSegment = $segments[count($segments) - 1];
            if ($lastSegment->endAt !== null && $now < $lastSegment->endAt) {
                throw new InvalidPunchTransitionException('Der neue Arbeitsblock darf nicht vor dem Ende des vorherigen Blocks beginnen.');
            }
        }

        $segments[] = new TimeInterval($now, null, $workLocation);

        return new PunchState(
            status: PunchSessionStatus::Working,
            segments: $segments,
            breaks: $state->breaks,
        );
    }

    public function startBreak(PunchState $state, \DateTimeImmutable $now): PunchState
    {
        if ($state->status !== PunchSessionStatus::Working) {
            throw new InvalidPunchTransitionException(sprintf('Eine Pause kann nur im Status "Anwesend" gestartet werden (aktuell: "%s").', $state->status->label()));
        }

        $activeSegment = $state->activeSegment();
        if ($activeSegment === null) {
            throw new InvalidPunchTransitionException('Kein offener Arbeitsblock fuer den Pausenbeginn vorhanden.');
        }

        if ($now < $activeSegment->startAt) {
            throw new InvalidPunchTransitionException('Der Pausenbeginn darf nicht vor dem Arbeitsbeginn liegen.');
        }

        $breaks = $state->breaks;
        if ($breaks !== []) {
            $lastBreak = $breaks[count($breaks) - 1];
            if ($lastBreak->endAt !== null && $now < $lastBreak->endAt) {
                throw new InvalidPunchTransitionException('Die neue Pause darf nicht vor dem Ende der vorherigen Pause beginnen.');
            }
        }

        $breaks[] = new TimeInterval($now, null);

        return new PunchState(
            status: PunchSessionStatus::OnBreak,
            segments: $state->segments,
            breaks: $breaks,
        );
    }

    public function endBreak(PunchState $state, \DateTimeImmutable $now): PunchState
    {
        if ($state->status !== PunchSessionStatus::OnBreak) {
            throw new InvalidPunchTransitionException(sprintf('Eine Pause kann nur im Status "In Pause" beendet werden (aktuell: "%s").', $state->status->label()));
        }

        $breaks = $state->breaks;
        $lastIndex = count($breaks) - 1;
        if ($lastIndex < 0 || !$breaks[$lastIndex]->isOpen()) {
            throw new InvalidPunchTransitionException('Keine laufende Pause zum Beenden vorhanden.');
        }

        $openBreak = $breaks[$lastIndex];
        if ($now < $openBreak->startAt) {
            throw new InvalidPunchTransitionException('Das Pausenende darf nicht vor dem Pausenbeginn liegen.');
        }

        $breaks[$lastIndex] = $openBreak->close($now);

        return new PunchState(
            status: PunchSessionStatus::Working,
            segments: $state->segments,
            breaks: array_values($breaks),
        );
    }

    public function checkOut(PunchState $state, \DateTimeImmutable $now): PunchState
    {
        if ($state->status === PunchSessionStatus::OnBreak) {
            throw new InvalidPunchTransitionException('Bitte beenden Sie zuerst Ihre laufende Pause, bevor Sie auschecken.');
        }

        if ($state->status !== PunchSessionStatus::Working) {
            throw new InvalidPunchTransitionException(sprintf('Auschecken ist im Status "%s" nicht moeglich.', $state->status->label()));
        }

        $segments = $state->segments;
        $lastIndex = count($segments) - 1;
        if ($lastIndex < 0 || !$segments[$lastIndex]->isOpen()) {
            throw new InvalidPunchTransitionException('Kein offener Arbeitsblock zum Auschecken vorhanden.');
        }

        $openSegment = $segments[$lastIndex];
        if ($now < $openSegment->startAt) {
            throw new InvalidPunchTransitionException('Das Arbeitsende darf nicht vor dem Arbeitsbeginn liegen.');
        }

        if ($state->breaks !== []) {
            $lastBreak = $state->breaks[count($state->breaks) - 1];
            if ($lastBreak->endAt !== null && $now < $lastBreak->endAt) {
                throw new InvalidPunchTransitionException('Das Arbeitsende darf nicht vor dem Ende der letzten Pause liegen.');
            }
        }

        $segments[$lastIndex] = $openSegment->close($now);

        return new PunchState(
            status: PunchSessionStatus::CheckedOut,
            segments: array_values($segments),
            breaks: $state->breaks,
        );
    }
}
