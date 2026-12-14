<?php

declare(strict_types=1);

namespace App\Reporting\Application\AreaSchedule;

final readonly class AreaScheduleDayEventView
{
    public function __construct(
        public string $label,
        public string $variant,
        public ?string $privateNote = null,
        public bool $enteredByEmployee = false,
    ) {
    }
}
