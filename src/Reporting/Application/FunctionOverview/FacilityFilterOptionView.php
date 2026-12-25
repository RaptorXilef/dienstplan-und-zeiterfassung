<?php

declare(strict_types=1);

namespace App\Reporting\Application\FunctionOverview;

final readonly class FacilityFilterOptionView
{
    public function __construct(
        public string $id,
        public string $name,
        public bool $selected,
    ) {
    }
}
