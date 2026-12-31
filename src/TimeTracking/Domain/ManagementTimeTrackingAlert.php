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
        public string $alertKey = '',
        public bool $isAcknowledged = false,
        public ?\DateTimeImmutable $acknowledgedAtUtc = null,
    ) {
    }

    public static function buildKey(
        ManagementAlertType $type,
        string $staffId,
        string $latestTriggerDateIso,
        int $observedValue,
    ): string {
        return hash('sha256', sprintf(
            'v1|%s|%s|%s|%d',
            $type->value,
            $staffId,
            $latestTriggerDateIso,
            $observedValue,
        ));
    }

    public function withAcknowledgment(\DateTimeImmutable $acknowledgedAtUtc): self
    {
        return new self(
            staffId: $this->staffId,
            staffDisplayName: $this->staffDisplayName,
            areaName: $this->areaName,
            type: $this->type,
            observedValue: $this->observedValue,
            thresholdValue: $this->thresholdValue,
            windowDays: $this->windowDays,
            recentEntries: $this->recentEntries,
            summaryMessage: $this->summaryMessage,
            alertKey: $this->alertKey,
            isAcknowledged: true,
            acknowledgedAtUtc: $acknowledgedAtUtc,
        );
    }
}
