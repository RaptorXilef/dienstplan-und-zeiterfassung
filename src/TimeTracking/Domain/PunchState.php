<?php

declare(strict_types=1);

namespace App\TimeTracking\Domain;

final readonly class PunchState
{
    /**
     * @param list<TimeInterval> $segments
     * @param list<TimeInterval> $breaks
     */
    public function __construct(
        public PunchSessionStatus $status,
        public array $segments = [],
        public array $breaks = [],
    ) {
    }

    public static function initial(): self
    {
        return new self(PunchSessionStatus::NotStarted, [], []);
    }

    public function activeSegment(): ?TimeInterval
    {
        $count = count($this->segments);
        if ($count === 0) {
            return null;
        }

        $last = $this->segments[$count - 1];

        return $last->isOpen() ? $last : null;
    }

    public function activeBreak(): ?TimeInterval
    {
        $count = count($this->breaks);
        if ($count === 0) {
            return null;
        }

        $last = $this->breaks[$count - 1];

        return $last->isOpen() ? $last : null;
    }
}
