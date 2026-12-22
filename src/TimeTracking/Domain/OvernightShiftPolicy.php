<?php

declare(strict_types=1);

namespace App\TimeTracking\Domain;

final readonly class OvernightShiftPolicy
{
    public const int MAX_ACTIVE_OVERNIGHT_HOURS = 16;
    public const int MAX_ACTIVE_OVERNIGHT_SECONDS = 57600;
    public const string DEFAULT_TIMEZONE = 'Europe/Berlin';

    /**
     * Returns true when an open record from yesterday (Europe/Berlin) is still within the
     * 16-hour active overnight shift window and should NOT be flagged as a forgotten punch-out.
     */
    public function isActiveOvernightShift(
        PunchSessionStatus $status,
        \DateTimeImmutable $workDate,
        ?\DateTimeImmutable $shiftStartAt,
        \DateTimeImmutable $now,
    ): bool {
        if ($status !== PunchSessionStatus::Working && $status !== PunchSessionStatus::OnBreak) {
            return false;
        }

        if ($shiftStartAt === null) {
            return false;
        }

        $yesterdayIso = $now->setTime(0, 0, 0)->modify('-1 day')->format('Y-m-d');

        if ($workDate->format('Y-m-d') !== $yesterdayIso) {
            return false;
        }

        $elapsedSeconds = $now->getTimestamp() - $shiftStartAt->getTimestamp();

        return $elapsedSeconds >= 0 && $elapsedSeconds <= self::MAX_ACTIVE_OVERNIGHT_SECONDS;
    }

    /**
     * @param list<TimeInterval> $physicalSegments
     * @param list<TimeInterval> $billedSegments
     */
    public function resolveShiftStartAt(array $physicalSegments, array $billedSegments): ?\DateTimeImmutable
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

    /**
     * @param list<TimeInterval> $physicalSegments
     * @param list<TimeInterval> $billedSegments
     */
    public function isActiveOvernightFromIntervals(
        PunchSessionStatus $status,
        \DateTimeImmutable $workDate,
        array $physicalSegments,
        array $billedSegments,
        \DateTimeImmutable $now,
    ): bool {
        return $this->isActiveOvernightShift(
            status: $status,
            workDate: $workDate,
            shiftStartAt: $this->resolveShiftStartAt($physicalSegments, $billedSegments),
            now: $now,
        );
    }

    public function formatActiveOvernightBadge(\DateTimeImmutable $workDate, \DateTimeImmutable $shiftStartAt): string
    {
        return sprintf(
            'Nachtschicht vom %s (laeuft seit %s)',
            $workDate->format('d.m.Y'),
            $shiftStartAt->format('H:i'),
        );
    }
}
