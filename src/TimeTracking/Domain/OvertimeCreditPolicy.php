<?php

declare(strict_types=1);

namespace App\TimeTracking\Domain;

use App\Contracts\Workspace\OvertimeCreditRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;

final readonly class OvertimeCreditPolicy
{
    public function calculateMinutesFromHoursAndMinutes(int $hours, int $minutes): int
    {
        if ($hours < 0 || $hours > 24) {
            throw new OvertimeCreditValidationException('Stunden muessen zwischen 0 und 24 liegen.');
        }

        if ($minutes < 0 || $minutes > 59) {
            throw new OvertimeCreditValidationException('Minuten muessen zwischen 0 und 59 liegen.');
        }

        $totalMinutes = ($hours * 60) + $minutes;
        $this->assertValidMinutes($totalMinutes);

        return $totalMinutes;
    }

    public function assertValidMinutes(int $minutes): void
    {
        if ($minutes < OvertimeCreditRecord::MIN_MINUTES) {
            throw new OvertimeCreditValidationException('Die gutzuschreibende Mehrzeit muss groesser als 00:00 h sein (mindestens 1 Minute).');
        }

        if ($minutes > OvertimeCreditRecord::MAX_MINUTES) {
            throw new OvertimeCreditValidationException('Pro Einzelgutschrift duerfen maximal 24:00 h (1440 Minuten) vergeben werden.');
        }
    }

    public function createGrant(
        string $id,
        string $facilityId,
        string $staffId,
        string $creditDateIso,
        int $minutes,
        ?string $reasonPreset,
        ?string $customReasonNote,
        string $grantedByUserId,
        string $grantedByName,
        \DateTimeImmutable $grantedAt,
    ): OvertimeCreditRecord {
        $trimmedDate = trim($creditDateIso);
        if (!OvertimeCreditRecord::isValidIsoDate($trimmedDate)) {
            throw new OvertimeCreditValidationException('Bitte geben Sie ein gueltiges Bezugsdatum im Format JJJJ-MM-TT an.');
        }

        $calendarYear = (int) substr($trimmedDate, 0, 4);
        if ($calendarYear < WorkspaceSnapshot::MIN_PLANNING_YEAR || $calendarYear > WorkspaceSnapshot::MAX_PLANNING_YEAR) {
            throw new OvertimeCreditValidationException(sprintf('Das Bezugsdatum muss zwischen %d und %d liegen.', WorkspaceSnapshot::MIN_PLANNING_YEAR, WorkspaceSnapshot::MAX_PLANNING_YEAR));
        }

        $this->assertValidMinutes($minutes);
        $resolvedReason = OvertimeCreditReasonPresets::resolvePresetAndReason($reasonPreset, $customReasonNote);

        return new OvertimeCreditRecord(
            id: $id,
            facilityId: $facilityId,
            staffId: $staffId,
            creditDate: $trimmedDate,
            minutes: $minutes,
            reasonPreset: $resolvedReason['preset'],
            reason: $resolvedReason['reason'],
            grantedByUserId: $grantedByUserId,
            grantedByName: $grantedByName,
            grantedAt: $grantedAt,
        );
    }

    public function revoke(
        OvertimeCreditRecord $record,
        string $revokedByUserId,
        string $revokedByName,
        \DateTimeImmutable $revokedAt,
        string $revocationReason,
    ): OvertimeCreditRecord {
        if (!$record->isActive()) {
            throw new OvertimeCreditValidationException('Diese Mehrzeit-Gutschrift wurde bereits storniert.');
        }

        $trimmedReason = trim($revocationReason);
        $reasonLength = mb_strlen($trimmedReason);
        if ($reasonLength < OvertimeCreditRecord::MIN_REASON_LENGTH) {
            throw new OvertimeCreditValidationException(sprintf('Bitte geben Sie einen Stornierungsgrund mit mindestens %d Zeichen an.', OvertimeCreditRecord::MIN_REASON_LENGTH));
        }

        if ($reasonLength > OvertimeCreditRecord::MAX_REASON_LENGTH) {
            throw new OvertimeCreditValidationException(sprintf('Der Stornierungsgrund darf hoechstens %d Zeichen enthalten.', OvertimeCreditRecord::MAX_REASON_LENGTH));
        }

        return $record->withRevocation(
            revokedByUserId: $revokedByUserId,
            revokedByName: $revokedByName,
            revokedAt: $revokedAt,
            revocationReason: $trimmedReason,
        );
    }
}
