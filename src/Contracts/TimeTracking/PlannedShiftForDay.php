<?php

declare(strict_types=1);

namespace App\Contracts\TimeTracking;

final readonly class PlannedShiftForDay
{
    /**
     * @param list<array{startHour: int, startMinute: int, endHour: int, endMinute: int}> $additionalBlocks
     */
    public function __construct(
        public string $date,
        public int $block1StartHour,
        public int $block1StartMinute,
        public int $block1EndHour,
        public int $block1EndMinute,
        public ?int $block2StartHour = null,
        public ?int $block2StartMinute = null,
        public ?int $block2EndHour = null,
        public ?int $block2EndMinute = null,
        public ?string $dayNote = null,
        public array $additionalBlocks = [],
    ) {
    }

    public function hasSecondBlock(): bool
    {
        return $this->block2StartHour !== null
            && $this->block2StartMinute !== null
            && $this->block2EndHour !== null
            && $this->block2EndMinute !== null;
    }

    public function formatBlock1Start(): string
    {
        return sprintf('%02d:%02d', $this->block1StartHour, $this->block1StartMinute);
    }

    public function formatBlock1End(): string
    {
        return sprintf('%02d:%02d', $this->block1EndHour, $this->block1EndMinute);
    }

    public function formatFinalEnd(): string
    {
        if ($this->additionalBlocks !== []) {
            $last = $this->additionalBlocks[count($this->additionalBlocks) - 1];

            return sprintf('%02d:%02d', $last['endHour'], $last['endMinute']);
        }

        if ($this->hasSecondBlock()) {
            return sprintf('%02d:%02d', $this->block2EndHour, $this->block2EndMinute);
        }

        return $this->formatBlock1End();
    }

    public function formatSummary(): string
    {
        $summary = $this->formatBlock1Start().'-'.$this->formatBlock1End();
        if ($this->hasSecondBlock()) {
            $summary .= sprintf(
                ', %02d:%02d-%02d:%02d',
                $this->block2StartHour,
                $this->block2StartMinute,
                $this->block2EndHour,
                $this->block2EndMinute,
            );
        }
        foreach ($this->additionalBlocks as $extra) {
            $summary .= sprintf(
                ', %02d:%02d-%02d:%02d',
                $extra['startHour'],
                $extra['startMinute'],
                $extra['endHour'],
                $extra['endMinute'],
            );
        }

        return $summary;
    }

    public function plannedStartDateTime(\DateTimeZone $timezone): \DateTimeImmutable
    {
        return new \DateTimeImmutable(
            sprintf('%s %02d:%02d:00', $this->date, $this->block1StartHour, $this->block1StartMinute),
            $timezone,
        );
    }

    public function plannedEndDateTime(\DateTimeZone $timezone): \DateTimeImmutable
    {
        if ($this->additionalBlocks !== []) {
            $last = $this->additionalBlocks[count($this->additionalBlocks) - 1];
            $endHour = $last['endHour'];
            $endMinute = $last['endMinute'];
        } else {
            $endHour = $this->hasSecondBlock() ? $this->block2EndHour : $this->block1EndHour;
            $endMinute = $this->hasSecondBlock() ? $this->block2EndMinute : $this->block1EndMinute;
        }

        return new \DateTimeImmutable(
            sprintf('%s %02d:%02d:00', $this->date, $endHour, $endMinute),
            $timezone,
        );
    }

    public function plannedDurationMinutes(): int
    {
        $totalMinutes = max(
            0,
            ($this->block1EndHour * 60 + $this->block1EndMinute) - ($this->block1StartHour * 60 + $this->block1StartMinute),
        );

        if ($this->hasSecondBlock()) {
            $totalMinutes += max(
                0,
                (($this->block2EndHour ?? 0) * 60 + ($this->block2EndMinute ?? 0))
                - (($this->block2StartHour ?? 0) * 60 + ($this->block2StartMinute ?? 0)),
            );
        }

        foreach ($this->additionalBlocks as $extra) {
            $totalMinutes += max(
                0,
                ($extra['endHour'] * 60 + $extra['endMinute'])
                - ($extra['startHour'] * 60 + $extra['startMinute']),
            );
        }

        return $totalMinutes;
    }
}
