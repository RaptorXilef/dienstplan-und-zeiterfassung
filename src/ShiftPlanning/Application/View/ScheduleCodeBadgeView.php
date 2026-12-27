<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Application\View;

use App\SharedKernel\Domain\ScheduleCodeDefinition;

final readonly class ScheduleCodeBadgeView
{
    public function __construct(
        public string $code,
        public string $fullName,
        public string $cssSlug,
        public string $effectSummary,
        public string $origin,
        public bool $isSensitive,
        public string $effectExplanation = '',
    ) {
    }

    public static function fromDefinition(ScheduleCodeDefinition $definition): self
    {
        return new self(
            code: $definition->code,
            fullName: $definition->fullName,
            cssSlug: $definition->cssSlug(),
            effectSummary: $definition->effectSummaryLabel(),
            origin: $definition->origin->value,
            isSensitive: $definition->isSensitive,
            effectExplanation: $definition->effectExplanationText(),
        );
    }

    /**
     * @return array{
     *     code: string,
     *     fullName: string,
     *     cssSlug: string,
     *     effectSummary: string,
     *     effectExplanation: string,
     *     origin: string,
     *     isSensitive: bool,
     * }
     */
    public function toArray(): array
    {
        return [
            'code' => $this->code,
            'fullName' => $this->fullName,
            'cssSlug' => $this->cssSlug,
            'effectSummary' => $this->effectSummary,
            'effectExplanation' => $this->effectExplanation,
            'origin' => $this->origin,
            'isSensitive' => $this->isSensitive,
        ];
    }
}
