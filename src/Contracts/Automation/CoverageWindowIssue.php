<?php

declare(strict_types=1);

namespace App\Contracts\Automation;

final readonly class CoverageWindowIssue
{
    public function __construct(
        public string $startFormatted,
        public string $endFormatted,
        public int $observedStaff,
        public int $observedQualifiedAdults,
        public bool $keyHolderCovered,
        public string $reason,
        public bool $isHardViolation = true,
    ) {
    }

    public function formatSummary(): string
    {
        return sprintf('%s-%s: %s', $this->startFormatted, $this->endFormatted, $this->reason);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'startFormatted' => $this->startFormatted,
            'endFormatted' => $this->endFormatted,
            'observedStaff' => $this->observedStaff,
            'observedQualifiedAdults' => $this->observedQualifiedAdults,
            'keyHolderCovered' => $this->keyHolderCovered,
            'reason' => $this->reason,
            'isHardViolation' => $this->isHardViolation,
            'summary' => $this->formatSummary(),
        ];
    }
}
