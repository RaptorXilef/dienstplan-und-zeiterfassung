<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Domain;

final readonly class QuotaEvaluationResult
{
    /**
     * @param list<QuotaDayEvaluation> $days
     */
    public function __construct(
        public array $days,
        public bool $hasQuotaConflict,
        public ?string $warningSummary,
    ) {
    }
}
