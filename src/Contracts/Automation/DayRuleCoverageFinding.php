<?php

declare(strict_types=1);

namespace App\Contracts\Automation;

final readonly class DayRuleCoverageFinding
{
    /**
     * @param list<CoverageWindowIssue> $issues
     */
    public function __construct(
        public string $ruleId,
        public string $ruleName,
        public ?string $areaId,
        public ?string $areaName,
        public int $dayOfWeek,
        public string $windowStartFormatted,
        public string $windowEndFormatted,
        public int $minStaff,
        public ?int $idealStaff,
        public ?int $maxStaff,
        public int $minQualifiedAdults,
        public bool $requireKeyHolder,
        public int $minObservedStaff,
        public int $maxObservedStaff,
        public int $minObservedQualifiedAdults,
        public bool $keyHolderCovered,
        public CoverageStatus $status,
        public array $issues = [],
    ) {
    }

    public function scopeLabel(): string
    {
        return $this->areaName ?? 'Gesamthaus';
    }

    public function timeRangeLabel(): string
    {
        return sprintf('%s-%s', $this->windowStartFormatted, $this->windowEndFormatted);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'ruleId' => $this->ruleId,
            'ruleName' => $this->ruleName,
            'areaId' => $this->areaId,
            'areaName' => $this->areaName,
            'scopeLabel' => $this->scopeLabel(),
            'dayOfWeek' => $this->dayOfWeek,
            'windowStartFormatted' => $this->windowStartFormatted,
            'windowEndFormatted' => $this->windowEndFormatted,
            'timeRangeLabel' => $this->timeRangeLabel(),
            'minStaff' => $this->minStaff,
            'idealStaff' => $this->idealStaff,
            'maxStaff' => $this->maxStaff,
            'minQualifiedAdults' => $this->minQualifiedAdults,
            'requireKeyHolder' => $this->requireKeyHolder,
            'minObservedStaff' => $this->minObservedStaff,
            'maxObservedStaff' => $this->maxObservedStaff,
            'minObservedQualifiedAdults' => $this->minObservedQualifiedAdults,
            'keyHolderCovered' => $this->keyHolderCovered,
            'status' => $this->status->value,
            'statusLabel' => $this->status->label(),
            'issues' => array_map(
                static fn (CoverageWindowIssue $issue): array => $issue->toArray(),
                $this->issues,
            ),
        ];
    }
}
