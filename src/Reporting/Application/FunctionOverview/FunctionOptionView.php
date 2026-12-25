<?php

declare(strict_types=1);

namespace App\Reporting\Application\FunctionOverview;

final readonly class FunctionOptionView
{
    public function __construct(
        public string $code,
        public string $label,
        public bool $selected,
        public int $memberCount,
        public bool $isBuiltInFlag = false,
    ) {
    }
}
