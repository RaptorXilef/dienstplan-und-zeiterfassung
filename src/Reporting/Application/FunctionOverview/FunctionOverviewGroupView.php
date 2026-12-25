<?php

declare(strict_types=1);

namespace App\Reporting\Application\FunctionOverview;

final readonly class FunctionOverviewGroupView
{
    /**
     * @param list<FunctionOverviewMemberView> $members
     */
    public function __construct(
        public string $code,
        public string $label,
        public array $members,
    ) {
    }
}
