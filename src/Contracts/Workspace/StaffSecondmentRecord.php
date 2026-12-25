<?php

declare(strict_types=1);

namespace App\Contracts\Workspace;

final readonly class StaffSecondmentRecord
{
    public const int MAX_NOTE_LENGTH = 255;

    public string $id;
    public string $carrierId;
    public string $staffId;
    public string $sourceFacilityId;
    public string $targetFacilityId;
    public ?string $targetAreaId;
    public string $startDate;
    public string $endDate;
    public ?string $note;
    public string $createdByUserId;
    public \DateTimeImmutable $createdAt;
    public ?\DateTimeImmutable $cancelledAt;
    public ?string $cancelledByUserId;

    public function __construct(
        string $id,
        string $carrierId,
        string $staffId,
        string $sourceFacilityId,
        string $targetFacilityId,
        string $startDate,
        string $endDate,
        string $createdByUserId,
        \DateTimeImmutable $createdAt,
        ?string $targetAreaId = null,
        ?string $note = null,
        ?\DateTimeImmutable $cancelledAt = null,
        ?string $cancelledByUserId = null,
    ) {
        $trimmedId = trim($id);
        $trimmedCarrierId = trim($carrierId);
        $trimmedStaffId = trim($staffId);
        $trimmedSourceFacilityId = trim($sourceFacilityId);
        $trimmedTargetFacilityId = trim($targetFacilityId);
        $trimmedStartDate = trim($startDate);
        $trimmedEndDate = trim($endDate);
        $trimmedCreatedBy = trim($createdByUserId);

        if ($trimmedId === '') {
            throw new \InvalidArgumentException('Abordnungs-ID darf nicht leer sein.');
        }

        if ($trimmedCarrierId === '') {
            throw new \InvalidArgumentException('Traeger-ID darf fuer eine Abordnung nicht leer sein.');
        }

        if ($trimmedStaffId === '') {
            throw new \InvalidArgumentException('Mitarbeiter-ID darf nicht leer sein.');
        }

        if ($trimmedSourceFacilityId === '' || $trimmedTargetFacilityId === '') {
            throw new \InvalidArgumentException('Quell- und Ziel-Einrichtung muessen angegeben werden.');
        }

        if ($trimmedSourceFacilityId === $trimmedTargetFacilityId) {
            throw new \InvalidArgumentException('Quell- und Ziel-Einrichtung duerfen fuer eine Abordnung nicht identisch sein.');
        }

        if (!self::isValidIsoDate($trimmedStartDate)) {
            throw new \InvalidArgumentException(sprintf('Ungueltiges Startdatum "%s" (erwartet JJJJ-MM-TT).', $trimmedStartDate));
        }

        if (!self::isValidIsoDate($trimmedEndDate)) {
            throw new \InvalidArgumentException(sprintf('Ungueltiges Enddatum "%s" (erwartet JJJJ-MM-TT).', $trimmedEndDate));
        }

        if ($trimmedStartDate > $trimmedEndDate) {
            throw new \InvalidArgumentException(sprintf('Startdatum (%s) darf nicht nach dem Enddatum (%s) liegen.', $trimmedStartDate, $trimmedEndDate));
        }

        if ($trimmedCreatedBy === '') {
            throw new \InvalidArgumentException('Erstellender Benutzer muss dokumentiert sein.');
        }

        $trimmedTargetAreaId = $targetAreaId !== null ? trim($targetAreaId) : null;
        if ($trimmedTargetAreaId === '') {
            $trimmedTargetAreaId = null;
        }

        $trimmedNote = $note !== null ? trim($note) : null;
        if ($trimmedNote === '') {
            $trimmedNote = null;
        }
        if ($trimmedNote !== null && mb_strlen($trimmedNote) > self::MAX_NOTE_LENGTH) {
            throw new \InvalidArgumentException(sprintf('Hinweis darf maximal %d Zeichen lang sein.', self::MAX_NOTE_LENGTH));
        }

        $utc = new \DateTimeZone('UTC');
        $normalizedCancelledAt = $cancelledAt?->setTimezone($utc);
        $normalizedCancelledBy = $cancelledByUserId !== null ? trim($cancelledByUserId) : null;
        if ($normalizedCancelledBy === '') {
            $normalizedCancelledBy = null;
        }
        if ($normalizedCancelledAt !== null && $normalizedCancelledBy === null) {
            throw new \InvalidArgumentException('Stornierender Benutzer muss dokumentiert sein.');
        }

        $this->id = $trimmedId;
        $this->carrierId = $trimmedCarrierId;
        $this->staffId = $trimmedStaffId;
        $this->sourceFacilityId = $trimmedSourceFacilityId;
        $this->targetFacilityId = $trimmedTargetFacilityId;
        $this->targetAreaId = $trimmedTargetAreaId;
        $this->startDate = $trimmedStartDate;
        $this->endDate = $trimmedEndDate;
        $this->note = $trimmedNote;
        $this->createdByUserId = $trimmedCreatedBy;
        $this->createdAt = $createdAt->setTimezone($utc);
        $this->cancelledAt = $normalizedCancelledAt;
        $this->cancelledByUserId = $normalizedCancelledBy;
    }

    public function isActive(): bool
    {
        return $this->cancelledAt === null;
    }

    public function coversDate(string $dateIso): bool
    {
        return $this->isActive() && $dateIso >= $this->startDate && $dateIso <= $this->endDate;
    }

    public function overlapsRange(string $fromIso, string $toIso): bool
    {
        return $this->isActive() && $this->startDate <= $toIso && $this->endDate >= $fromIso;
    }

    public function startDateGerman(): string
    {
        return (new \DateTimeImmutable($this->startDate.' 00:00:00', new \DateTimeZone('UTC')))->format('d.m.Y');
    }

    public function endDateGerman(): string
    {
        return (new \DateTimeImmutable($this->endDate.' 00:00:00', new \DateTimeZone('UTC')))->format('d.m.Y');
    }

    public function withCancelled(string $cancelledByUserId, \DateTimeImmutable $cancelledAt): self
    {
        return new self(
            id: $this->id,
            carrierId: $this->carrierId,
            staffId: $this->staffId,
            sourceFacilityId: $this->sourceFacilityId,
            targetFacilityId: $this->targetFacilityId,
            startDate: $this->startDate,
            endDate: $this->endDate,
            createdByUserId: $this->createdByUserId,
            createdAt: $this->createdAt,
            targetAreaId: $this->targetAreaId,
            note: $this->note,
            cancelledAt: $cancelledAt,
            cancelledByUserId: $cancelledByUserId,
        );
    }

    public function withEndDate(string $newEndDate): self
    {
        return new self(
            id: $this->id,
            carrierId: $this->carrierId,
            staffId: $this->staffId,
            sourceFacilityId: $this->sourceFacilityId,
            targetFacilityId: $this->targetFacilityId,
            startDate: $this->startDate,
            endDate: $newEndDate,
            createdByUserId: $this->createdByUserId,
            createdAt: $this->createdAt,
            targetAreaId: $this->targetAreaId,
            note: $this->note,
            cancelledAt: $this->cancelledAt,
            cancelledByUserId: $this->cancelledByUserId,
        );
    }

    public static function isValidIsoDate(string $dateIso): bool
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $dateIso, $matches) !== 1) {
            return false;
        }

        return checkdate((int) $matches[2], (int) $matches[3], (int) $matches[1]);
    }
}
