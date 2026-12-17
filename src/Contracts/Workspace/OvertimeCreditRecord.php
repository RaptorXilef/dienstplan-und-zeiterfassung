<?php

declare(strict_types=1);

namespace App\Contracts\Workspace;

use App\SharedKernel\Domain\Minutes;

/**
 * Immutable audit-safe manual overtime credit record granted by facility management
 * (e.g. compensating cancelled MPA, home preparation, or special work outside regular shifts).
 *
 * Active credits contribute strictly positive net overtime minutes without altering
 * contract target (Soll), physical presence logs, or ArbZG shift-break calculations.
 * Revoked credits remain visible in the audit history and contribute 0 minutes.
 */
final readonly class OvertimeCreditRecord
{
    public const int MIN_MINUTES = 1;
    public const int MAX_MINUTES = 1440;
    public const int MIN_REASON_LENGTH = 3;
    public const int MAX_REASON_LENGTH = 500;

    public string $id;
    public string $facilityId;
    public string $staffId;
    public string $creditDate;
    public int $minutes;
    public string $reasonPreset;
    public string $reason;
    public string $grantedByUserId;
    public string $grantedByName;
    public \DateTimeImmutable $grantedAt;
    public ?\DateTimeImmutable $revokedAt;
    public ?string $revokedByUserId;
    public ?string $revokedByName;
    public ?string $revocationReason;

    public function __construct(
        string $id,
        string $facilityId,
        string $staffId,
        string $creditDate,
        int $minutes,
        string $reasonPreset,
        string $reason,
        string $grantedByUserId,
        string $grantedByName,
        \DateTimeImmutable $grantedAt,
        ?\DateTimeImmutable $revokedAt = null,
        ?string $revokedByUserId = null,
        ?string $revokedByName = null,
        ?string $revocationReason = null,
    ) {
        $trimmedId = trim($id);
        $trimmedFacilityId = trim($facilityId);
        $trimmedStaffId = trim($staffId);
        $trimmedCreditDate = trim($creditDate);
        $trimmedPreset = trim($reasonPreset);
        $trimmedReason = trim($reason);
        $trimmedGrantedByUserId = trim($grantedByUserId);
        $trimmedGrantedByName = trim($grantedByName);

        if ($trimmedId === '') {
            throw new \InvalidArgumentException('Gutschrift-ID darf nicht leer sein.');
        }

        if ($trimmedFacilityId === '') {
            throw new \InvalidArgumentException('Einrichtungs-ID darf nicht leer sein.');
        }

        if ($trimmedStaffId === '') {
            throw new \InvalidArgumentException('Mitarbeiter-ID darf nicht leer sein.');
        }

        if (!self::isValidIsoDate($trimmedCreditDate)) {
            throw new \InvalidArgumentException(sprintf('Ungueltiges Bezugsdatum "%s" (erwartet JJJJ-MM-TT).', $trimmedCreditDate));
        }

        if ($minutes < self::MIN_MINUTES || $minutes > self::MAX_MINUTES) {
            throw new \InvalidArgumentException(sprintf('Gutschrift muss zwischen %d und %d Minuten liegen, erhalten: %d.', self::MIN_MINUTES, self::MAX_MINUTES, $minutes));
        }

        if ($trimmedPreset === '' || mb_strlen($trimmedPreset) > 120) {
            throw new \InvalidArgumentException('Grund-Vorlage muss zwischen 1 und 120 Zeichen lang sein.');
        }

        $reasonLength = mb_strlen($trimmedReason);
        if ($reasonLength < self::MIN_REASON_LENGTH || $reasonLength > self::MAX_REASON_LENGTH) {
            throw new \InvalidArgumentException(sprintf('Begruendung muss zwischen %d und %d Zeichen lang sein.', self::MIN_REASON_LENGTH, self::MAX_REASON_LENGTH));
        }

        if ($trimmedGrantedByUserId === '' || $trimmedGrantedByName === '') {
            throw new \InvalidArgumentException('Freigebende Person muss vollstaendig dokumentiert sein.');
        }

        $utc = new \DateTimeZone('UTC');
        $normalizedGrantedAt = $grantedAt->setTimezone($utc);

        $normalizedRevokedAt = null;
        $normalizedRevokedByUserId = null;
        $normalizedRevokedByName = null;
        $normalizedRevocationReason = null;

        if ($revokedAt !== null) {
            $normalizedRevokedAt = $revokedAt->setTimezone($utc);
            $normalizedRevokedByUserId = $revokedByUserId !== null ? trim($revokedByUserId) : '';
            $normalizedRevokedByName = $revokedByName !== null ? trim($revokedByName) : '';
            $normalizedRevocationReason = $revocationReason !== null ? trim($revocationReason) : '';

            if ($normalizedRevokedByUserId === '' || $normalizedRevokedByName === '') {
                throw new \InvalidArgumentException('Stornierende Person muss vollstaendig dokumentiert sein.');
            }

            $revocationReasonLength = mb_strlen($normalizedRevocationReason);
            if ($revocationReasonLength < self::MIN_REASON_LENGTH || $revocationReasonLength > self::MAX_REASON_LENGTH) {
                throw new \InvalidArgumentException(sprintf('Stornierungsgrund muss zwischen %d und %d Zeichen lang sein.', self::MIN_REASON_LENGTH, self::MAX_REASON_LENGTH));
            }
        }

        $this->id = $trimmedId;
        $this->facilityId = $trimmedFacilityId;
        $this->staffId = $trimmedStaffId;
        $this->creditDate = $trimmedCreditDate;
        $this->minutes = $minutes;
        $this->reasonPreset = $trimmedPreset;
        $this->reason = $trimmedReason;
        $this->grantedByUserId = $trimmedGrantedByUserId;
        $this->grantedByName = $trimmedGrantedByName;
        $this->grantedAt = $normalizedGrantedAt;
        $this->revokedAt = $normalizedRevokedAt;
        $this->revokedByUserId = $normalizedRevokedByUserId;
        $this->revokedByName = $normalizedRevokedByName;
        $this->revocationReason = $normalizedRevocationReason;
    }

    public function isActive(): bool
    {
        return $this->revokedAt === null;
    }

    public function effectiveMinutes(): int
    {
        return $this->isActive() ? $this->minutes : 0;
    }

    public function isoYear(): int
    {
        return (int) $this->creditDateObject()->format('o');
    }

    public function isoWeek(): int
    {
        return (int) $this->creditDateObject()->format('W');
    }

    public function calendarYear(): int
    {
        return (int) substr($this->creditDate, 0, 4);
    }

    public function calendarMonth(): int
    {
        return (int) substr($this->creditDate, 5, 2);
    }

    public function creditDateGerman(): string
    {
        return $this->creditDateObject()->format('d.m.Y');
    }

    public function formattedSignedDuration(): string
    {
        return Minutes::fromInt($this->minutes)->formatSigned();
    }

    public function withFacilityId(string $facilityId): self
    {
        return new self(
            id: $this->id,
            facilityId: $facilityId,
            staffId: $this->staffId,
            creditDate: $this->creditDate,
            minutes: $this->minutes,
            reasonPreset: $this->reasonPreset,
            reason: $this->reason,
            grantedByUserId: $this->grantedByUserId,
            grantedByName: $this->grantedByName,
            grantedAt: $this->grantedAt,
            revokedAt: $this->revokedAt,
            revokedByUserId: $this->revokedByUserId,
            revokedByName: $this->revokedByName,
            revocationReason: $this->revocationReason,
        );
    }

    public function withRevocation(
        string $revokedByUserId,
        string $revokedByName,
        \DateTimeImmutable $revokedAt,
        string $revocationReason,
    ): self {
        return new self(
            id: $this->id,
            facilityId: $this->facilityId,
            staffId: $this->staffId,
            creditDate: $this->creditDate,
            minutes: $this->minutes,
            reasonPreset: $this->reasonPreset,
            reason: $this->reason,
            grantedByUserId: $this->grantedByUserId,
            grantedByName: $this->grantedByName,
            grantedAt: $this->grantedAt,
            revokedAt: $revokedAt,
            revokedByUserId: $revokedByUserId,
            revokedByName: $revokedByName,
            revocationReason: $revocationReason,
        );
    }

    public static function isValidIsoDate(string $dateIso): bool
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $dateIso, $matches) !== 1) {
            return false;
        }

        return checkdate((int) $matches[2], (int) $matches[3], (int) $matches[1]);
    }

    private function creditDateObject(): \DateTimeImmutable
    {
        return new \DateTimeImmutable($this->creditDate.' 00:00:00', new \DateTimeZone('UTC'));
    }
}
