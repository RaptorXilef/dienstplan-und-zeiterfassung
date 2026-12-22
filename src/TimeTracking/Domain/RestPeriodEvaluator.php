<?php

declare(strict_types=1);

namespace App\TimeTracking\Domain;

use App\SharedKernel\Domain\Minutes;

final readonly class RestPeriodEvaluator
{
    public const int ADULT_MIN_REST_MINUTES = 660; // 11h per Sec. 5 ArbZG
    public const int YOUTH_MIN_REST_MINUTES = 720; // 12h per Sec. 13 JArbSchG
    public const string CONTEXT_CHECK_IN = 'checkin';
    public const string CONTEXT_PLANNED_SHIFT = 'planned_shift';

    public function requiredRestMinutes(bool $isMinor): int
    {
        return $isMinor ? self::YOUTH_MIN_REST_MINUTES : self::ADULT_MIN_REST_MINUTES;
    }

    /**
     * Returns the latest closed end timestamp (preferring physical segments for Sec. 5 ArbZG).
     *
     * @param list<TimeInterval> $physicalSegments
     * @param list<TimeInterval> $billedSegments
     */
    public function latestClosedEndAt(array $physicalSegments, array $billedSegments): ?\DateTimeImmutable
    {
        $latest = $this->maxClosedEndAt($physicalSegments);

        return $latest ?? $this->maxClosedEndAt($billedSegments);
    }

    /**
     * Returns the earliest start timestamp (preferring physical segments for Sec. 5 ArbZG).
     *
     * @param list<TimeInterval> $physicalSegments
     * @param list<TimeInterval> $billedSegments
     */
    public function earliestStartAt(array $physicalSegments, array $billedSegments): ?\DateTimeImmutable
    {
        $source = $physicalSegments !== [] ? $physicalSegments : $billedSegments;
        if ($source === []) {
            return null;
        }

        $earliest = $source[0]->startAt;
        foreach ($source as $segment) {
            if ($segment->startAt->getTimestamp() < $earliest->getTimestamp()) {
                $earliest = $segment->startAt;
            }
        }

        return $earliest;
    }

    public function evaluate(
        ?\DateTimeImmutable $previousEndAt,
        \DateTimeImmutable $nextStartAt,
        bool $isMinor,
        string $context = self::CONTEXT_CHECK_IN,
    ): ?RestPeriodViolation {
        if ($previousEndAt === null) {
            return null;
        }

        $diffSeconds = $nextStartAt->getTimestamp() - $previousEndAt->getTimestamp();
        if ($diffSeconds < 0) {
            return null;
        }

        $observedMinutes = intdiv($diffSeconds, 60);
        $requiredMinutes = $this->requiredRestMinutes($isMinor);

        if ($observedMinutes >= $requiredMinutes) {
            return null;
        }

        $tz = $nextStartAt->getTimezone();
        $prevLocal = $previousEndAt->setTimezone($tz);
        $nextLocal = $nextStartAt;
        $lawLabel = $isMinor ? 'JArbSchG' : 'ArbZG';
        $requiredHours = $isMinor ? 12 : 11;
        $observedFormatted = Minutes::fromInt($observedMinutes)->format();

        if ($context === self::CONTEXT_PLANNED_SHIFT) {
            $message = sprintf(
                'Ruhezeit vor naechstem Dienst (%s Uhr) unterschritten: nur %s h statt mindestens %d Std. nach %s (Arbeitsende: %s Uhr).',
                $nextLocal->format('d.m.Y H:i'),
                $observedFormatted,
                $requiredHours,
                $lawLabel,
                $prevLocal->format('d.m.Y H:i'),
            );
        } else {
            $message = sprintf(
                'Ruhezeit unterschritten: nur %s h seit letztem Arbeitsende (%s Uhr) statt mindestens %d Std. nach %s.',
                $observedFormatted,
                $prevLocal->format('d.m.Y H:i'),
                $requiredHours,
                $lawLabel,
            );
        }

        return new RestPeriodViolation(
            previousEndAt: $previousEndAt,
            nextStartAt: $nextStartAt,
            observedRestMinutes: $observedMinutes,
            requiredRestMinutes: $requiredMinutes,
            isMinor: $isMinor,
            message: $message,
        );
    }

    /**
     * @param list<TimeInterval> $segments
     */
    private function maxClosedEndAt(array $segments): ?\DateTimeImmutable
    {
        $latest = null;
        foreach ($segments as $segment) {
            if ($segment->endAt === null) {
                continue;
            }
            if ($latest === null || $segment->endAt->getTimestamp() > $latest->getTimestamp()) {
                $latest = $segment->endAt;
            }
        }

        return $latest;
    }
}
