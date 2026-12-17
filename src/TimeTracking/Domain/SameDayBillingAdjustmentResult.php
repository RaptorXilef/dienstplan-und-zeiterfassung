<?php

declare(strict_types=1);

namespace App\TimeTracking\Domain;

final readonly class SameDayBillingAdjustmentResult
{
    /**
     * @param list<TimeInterval> $adjustedSegments
     */
    public function __construct(
        public array $adjustedSegments,
        public \DateTimeImmutable $previousBillingStart,
        public ?\DateTimeImmutable $previousBillingEnd,
        public \DateTimeImmutable $newBillingStart,
        public ?\DateTimeImmutable $newBillingEnd,
        public TrackedWorkTimeResult $calculation,
        public string $confirmedReason,
    ) {
    }
}
