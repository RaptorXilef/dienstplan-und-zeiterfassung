<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Domain;

final readonly class AbsenceRangeSegment
{
    /**
     * @param list<WorkdaySlot> $workdays
     */
    public function __construct(
        public string $startDateIso,
        public string $endDateIso,
        public array $workdays,
    ) {
        if ($workdays === []) {
            throw new \InvalidArgumentException('Ein Abwesenheits-Segment muss mindestens einen Werktag enthalten.');
        }
    }

    public function workdayCount(): int
    {
        return count($this->workdays);
    }

    public function formatGermanRange(): string
    {
        $start = WorkdayRangeExpander::parseIsoDate($this->startDateIso, 'Startdatum');
        $end = WorkdayRangeExpander::parseIsoDate($this->endDateIso, 'Enddatum');

        if ($this->startDateIso === $this->endDateIso) {
            return $start->format('d.m.Y');
        }

        return sprintf('%s - %s', $start->format('d.m.Y'), $end->format('d.m.Y'));
    }
}
