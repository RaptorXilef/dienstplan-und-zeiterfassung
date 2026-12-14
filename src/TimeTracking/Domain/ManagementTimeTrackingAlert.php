<?php

declare(strict_types=1);

namespace App\TimeTracking\Domain;

final readonly class ManagementTimeTrackingAlert
{
    /**
     * @param list<array{dateIso: string, dateLabel: string, minutes: int, reason: ?string}> $recentEntries
     */
    public function __construct(
        public string $staffId,
        public string $staffDisplayName,
        public ?string $areaName,
        public ManagementAlertType $type,
        public int $observedValue,
        public int $thresholdValue,
        public int $windowDays,
        public array $recentEntries,
        public string $summaryMessage,
    ) {
    }
}
