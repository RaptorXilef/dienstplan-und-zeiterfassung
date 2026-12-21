<?php

declare(strict_types=1);

namespace App\Reporting\Application\PersonalCalendar;

final readonly class CalendarDayEventView
{
    public function __construct(
        public string $id,
        public string $code,
        public string $title,
        public ?string $timeRange,
        public ?string $note,
        public ?string $privateNote,
        public bool $enteredByEmployee,
    ) {
    }
}
