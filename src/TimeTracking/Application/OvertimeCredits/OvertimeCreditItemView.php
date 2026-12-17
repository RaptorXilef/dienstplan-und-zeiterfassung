<?php

declare(strict_types=1);

namespace App\TimeTracking\Application\OvertimeCredits;

use App\Contracts\Workspace\OvertimeCreditRecord;
use App\SharedKernel\Domain\Minutes;

final readonly class OvertimeCreditItemView
{
    public function __construct(
        public string $id,
        public string $staffId,
        public string $staffDisplayName,
        public string $creditDateIso,
        public string $creditDateLabel,
        public int $minutes,
        public string $formattedSignedDuration,
        public float $decimalHours,
        public string $reasonPreset,
        public string $reason,
        public string $grantedByName,
        public string $grantedAtFormatted,
        public bool $isActive,
        public ?string $revokedAtFormatted = null,
        public ?string $revokedByName = null,
        public ?string $revocationReason = null,
    ) {
    }

    public static function fromRecord(
        OvertimeCreditRecord $record,
        string $staffDisplayName,
        \DateTimeZone $displayTimezone,
    ): self {
        $minutesObj = Minutes::fromInt($record->minutes);

        return new self(
            id: $record->id,
            staffId: $record->staffId,
            staffDisplayName: $staffDisplayName,
            creditDateIso: $record->creditDate,
            creditDateLabel: $record->creditDateGerman(),
            minutes: $record->minutes,
            formattedSignedDuration: $minutesObj->formatSigned(),
            decimalHours: $minutesObj->toDecimalHours(2),
            reasonPreset: $record->reasonPreset,
            reason: $record->reason,
            grantedByName: $record->grantedByName,
            grantedAtFormatted: $record->grantedAt->setTimezone($displayTimezone)->format('d.m.Y H:i'),
            isActive: $record->isActive(),
            revokedAtFormatted: $record->revokedAt?->setTimezone($displayTimezone)->format('d.m.Y H:i'),
            revokedByName: $record->revokedByName,
            revocationReason: $record->revocationReason,
        );
    }
}
