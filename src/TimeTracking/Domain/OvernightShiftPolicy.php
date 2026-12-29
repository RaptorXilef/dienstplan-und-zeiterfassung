<?php

declare(strict_types=1);

namespace App\TimeTracking\Domain;

final readonly class OvernightShiftPolicy
{
    public const int MAX_ACTIVE_OVERNIGHT_SECONDS = 57600;
    public const int MAX_EXPLICIT_OVERNIGHT_CHECKOUT_SECONDS = 129600;
    public const string DEFAULT_TIMEZONE = 'Europe/Berlin';

    /**
     * Returns true when an open record from yesterday (local timezone) is still within the
     * 16-hour active overnight shift window and should NOT be flagged as a forgotten punch-out.
     */
    public function isActiveOvernightShift(
        PunchSessionStatus $status,
        \DateTimeImmutable $workDate,
        ?\DateTimeImmutable $shiftStartAt,
        \DateTimeImmutable $now,
    ): bool {
        return $this->isWithinYesterdayWindow($status, $workDate, $shiftStartAt, $now, self::MAX_ACTIVE_OVERNIGHT_SECONDS);
    }

    /**
     * Returns true when an open record from yesterday can still be explicitly ended/checked out
     * by the employee (e.g. long shift > 16h past midnight or stale browser tab after 24:00),
     * while strictly blocking stale records from 2+ days ago or beyond 36 hours.
     */
    public function canExplicitlyCloseOpenYesterdayShift(
        PunchSessionStatus $status,
        \DateTimeImmutable $workDate,
        ?\DateTimeImmutable $shiftStartAt,
        \DateTimeImmutable $now,
        bool $hasTodayPunch = false,
    ): bool {
        if ($hasTodayPunch) {
            return false;
        }

        return $this->isWithinYesterdayWindow($status, $workDate, $shiftStartAt, $now, self::MAX_EXPLICIT_OVERNIGHT_CHECKOUT_SECONDS);
    }

    /**
     * Resolves the start timestamp of the currently running shift segment.
     * Prioritizes the currently open segment so earlier already-closed daytime blocks
     * (e.g. 07:30-12:00) never shorten the overnight window of a later evening/night block (e.g. 22:00-open).
     *
     * @param list<TimeInterval> $physicalSegments
     * @param list<TimeInterval> $billedSegments
     */
    public function resolveShiftStartAt(array $physicalSegments, array $billedSegments): ?\DateTimeImmutable
    {
        $source = $physicalSegments !== [] ? $physicalSegments : $billedSegments;
        if ($source === []) {
            return null;
        }

        $openStart = null;
        foreach ($source as $segment) {
            if ($segment->isOpen() && ($openStart === null || $segment->startAt->getTimestamp() > $openStart->getTimestamp())) {
                $openStart = $segment->startAt;
            }
        }
        if ($openStart !== null) {
            return $openStart;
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

    /**
     * @param list<TimeInterval> $physicalSegments
     * @param list<TimeInterval> $billedSegments
     */
    public function canExplicitlyCloseOpenYesterdayFromIntervals(
        PunchSessionStatus $status,
        \DateTimeImmutable $workDate,
        array $physicalSegments,
        array $billedSegments,
        \DateTimeImmutable $now,
        bool $hasTodayPunch = false,
    ): bool {
        return $this->canExplicitlyCloseOpenYesterdayShift(
            status: $status,
            workDate: $workDate,
            shiftStartAt: $this->resolveShiftStartAt($physicalSegments, $billedSegments),
            now: $now,
            hasTodayPunch: $hasTodayPunch,
        );
    }

    public function formatActiveOvernightBadge(
        \DateTimeImmutable $workDate,
        \DateTimeImmutable $shiftStartAt,
        ?\DateTimeZone $displayTimezone = null,
    ): string {
        $displayStart = $displayTimezone !== null ? $shiftStartAt->setTimezone($displayTimezone) : $shiftStartAt;

        return sprintf(
            'Nachtschicht vom %s (laeuft seit %s)',
            $workDate->format('d.m.Y'),
            $displayStart->format('H:i'),
        );
    }

    private function isWithinYesterdayWindow(
        PunchSessionStatus $status,
        \DateTimeImmutable $workDate,
        ?\DateTimeImmutable $shiftStartAt,
        \DateTimeImmutable $now,
        int $maxElapsedSeconds,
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

        return $elapsedSeconds >= 0 && $elapsedSeconds <= $maxElapsedSeconds;
    }
}
